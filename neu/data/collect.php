<?php
// Collects the avalanche bulletins on this server: current ones of the Alps outside Switzerland, and a daily Swiss snapshot for the history.
// Sources: CAAML v6 files of the EAWS services (avalanche.report), outlines of the EAWS micro-regions, SLF bulletin.

const REGIONS = ['AT-02', 'AT-03', 'AT-04', 'AT-05', 'AT-06', 'AT-07', 'AT-08', 'DE-BY', 'IT-32-BZ', 'IT-32-TN', 'IT-21', 'IT-23', 'IT-25', 'IT-34', 'IT-36', 'SI'];
const LEVELS = ['low' => 1, 'moderate' => 2, 'considerable' => 3, 'high' => 4, 'very_high' => 5];
const SIGNS = ['minus' => '-', 'neutral' => '', 'plus' => '+'];
const KEEP_DAYS = 14;
const OUTLINE_AGE = 30 * 86400;

/** Loads several addresses at the same time. Returns [address => text or null]. */
function fetchAll(array $urls): array
{
    $multi = curl_multi_init();
    curl_multi_setopt($multi, CURLMOPT_MAX_TOTAL_CONNECTIONS, 8);
    $handles = [];
    foreach (array_unique($urls) as $url) {
        $handle = curl_init($url);
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 40, CURLOPT_ENCODING => '', CURLOPT_USERAGENT => 'Bergwetter']);
        curl_multi_add_handle($multi, $handle);
        $handles[$url] = $handle;
    }
    do {
        $status = curl_multi_exec($multi, $running);
        if ($running) {
            curl_multi_select($multi, 1.0);
        }
    } while ($running && $status === CURLM_OK);
    $texts = [];
    foreach ($handles as $url => $handle) {
        $texts[$url] = curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 200 ? curl_multi_getcontent($handle) : null;
        curl_multi_remove_handle($multi, $handle);
    }
    curl_multi_close($multi);
    return $texts;
}

function readJson(string $file): ?array
{
    $text = is_file($file) ? @file_get_contents($file) : false;
    $data = $text === false ? null : json_decode($text, true);
    return is_array($data) ? $data : null;
}

/** Writes to a temporary file first, so a visitor never reads a half-written one. */
function writeJson(string $file, array $data): bool
{
    ini_set('serialize_precision', '-1');
    $text = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $temporary = $file . '.' . getmypid() . '.tmp';
    return $text !== false && @file_put_contents($temporary, $text) !== false && @rename($temporary, $file);
}

/** Outlines rounded to two decimals (about 1 km) keep the files small. */
function thinPolygons(?array $geometry): array
{
    $type = $geometry['type'] ?? '';
    $polygons = $type === 'MultiPolygon' ? $geometry['coordinates'] : ($type === 'Polygon' ? [$geometry['coordinates']] : []);
    $result = [];
    foreach ($polygons as $polygon) {
        $rings = [];
        foreach ($polygon as $ring) {
            $points = [];
            foreach ($ring as $point) {
                $rounded = [round($point[0], 2), round($point[1], 2)];
                if (!$points || end($points) !== $rounded) {
                    $points[] = $rounded;
                }
            }
            if (count($points) >= 4) {
                $rings[] = $points;
            }
        }
        if ($rings) {
            $result[] = $rings;
        }
    }
    return $result;
}

function localDay(int $time, string $zone): string
{
    return (new DateTimeImmutable('@' . $time))->setTimezone(new DateTimeZone($zone))->format('Y-m-d');
}

/** Outlines change rarely: loaded once a month, one region at a time to spare memory. */
function loadOutlines(string $store, callable $fetch, int $now): array
{
    $file = $store . '/outlines.json';
    $saved = readJson($file) ?? [];
    $today = localDay($now, 'Europe/Vienna');
    $changed = false;
    foreach (REGIONS as $region) {
        if (isset($saved[$region]) && $now - $saved[$region]['time'] < OUTLINE_AGE) {
            continue;
        }
        foreach (['https://regions.avalanches.org/micro-regions/', 'https://gitlab.com/eaws/eaws-regions/-/raw/master/public/micro-regions/'] as $base) {
            $url = $base . $region . '_micro-regions.geojson.json';
            $data = json_decode((string) ($fetch([$url])[$url] ?? ''), true);
            $shapes = [];
            foreach ($data['features'] ?? [] as $feature) {
                $props = $feature['properties'] ?? [];
                if (empty($props['id']) || (!empty($props['end_date']) && $props['end_date'] <= $today) || (!empty($props['start_date']) && $props['start_date'] > $today)) {
                    continue;
                }
                $shapes[$props['id']] = array_merge($shapes[$props['id']] ?? [], thinPolygons($feature['geometry'] ?? null));
            }
            unset($data);
            if ($shapes) {
                $saved[$region] = ['time' => $now, 'shapes' => $shapes];
                $changed = true;
                break;
            }
        }
    }
    if ($changed) {
        writeJson($file, $saved);
    }
    return $saved;
}

function collectAlps(string $store, callable $fetch, int $now): bool
{
    $outlines = loadOutlines($store, $fetch, $now);
    $dates = [localDay($now + 86400, 'Europe/Vienna'), localDay($now, 'Europe/Vienna'), localDay($now - 86400, 'Europe/Vienna'), localDay($now - 172800, 'Europe/Vienna')];
    $address = function (string $region, string $date): string {
        return 'https://static.avalanche.report/eaws_bulletins/' . $date . '/' . $date . '-' . $region . '.json';
    };
    $urls = [];
    foreach (REGIONS as $region) {
        foreach ($dates as $date) {
            $urls[] = $address($region, $date);
        }
    }
    $texts = $fetch($urls);
    if (!array_filter($texts)) {
        return false;
    }
    $features = [];
    $next = $now + 43200;
    foreach (REGIONS as $region) {
        // Tomorrow's bulletin appears in the late afternoon; until then today's is the current one.
        // If the new one is not out yet, the last one stays for up to two days: the app marks it as old.
        foreach ([[$dates[0], $now], [$dates[1], $now], [$dates[1], $now - 172800], [$dates[2], $now - 172800], [$dates[3], $now - 172800]] as [$date, $limit]) {
            $data = json_decode((string) ($texts[$address($region, $date)] ?? ''), true);
            $kept = 0;
            foreach ($data['bulletins'] ?? [] as $bulletin) {
                $end = strtotime($bulletin['validTime']['endTime'] ?? '');
                if ($end && $end <= $limit) {
                    continue;
                }
                $polygons = [];
                foreach ($bulletin['regions'] ?? [] as $item) {
                    $polygons = array_merge($polygons, $outlines[$region]['shapes'][$item['regionID'] ?? ''] ?? []);
                }
                if (!$polygons) {
                    continue;
                }
                $provider = $bulletin['source']['provider'] ?? $bulletin['source']['person'] ?? [];
                $tendency = $bulletin['tendency'] ?? [];
                $tendency = isset($tendency['tendencyType']) ? [$tendency] : $tendency;
                $features[] = ['type' => 'Feature', 'geometry' => ['type' => 'MultiPolygon', 'coordinates' => $polygons], 'properties' => [
                    'validTime' => $bulletin['validTime'] ?? null,
                    'dangerRatings' => $bulletin['dangerRatings'] ?? [],
                    'tendency' => array_values(array_map(function ($item) { return ['tendencyType' => $item['tendencyType'] ?? null]; }, $tendency)),
                    'avalancheProblems' => array_map(function ($item) { return ['problemType' => $item['problemType'] ?? null, 'elevation' => $item['elevation'] ?? null, 'aspects' => $item['aspects'] ?? []]; }, $bulletin['avalancheProblems'] ?? []),
                    'source' => ['name' => $provider['name'] ?? $region, 'website' => $provider['website'] ?? ''],
                    'region' => $region,
                ]];
                $kept++;
                // Look again as soon as this one ends, or every 10 minutes for 6 hours while a new one is missing.
                if ($end && $end > $now - 21600) {
                    $next = min($next, $end > $now ? $end : $now + 600);
                }
            }
            if ($kept) {
                break;
            }
        }
    }
    return writeJson($store . '/alps.json', ['updated' => gmdate('c', $now), 'next' => $next, 'type' => 'FeatureCollection', 'features' => $features]);
}

/** One Swiss snapshot per day. The evening bulletin counts for the day on which it ends. */
function collectHistory(string $store, callable $fetch, int $now): bool
{
    $url = 'https://aws.slf.ch/api/bulletin/caaml/en/geojson';
    $data = json_decode((string) ($fetch([$url])[$url] ?? ''), true);
    if (!is_array($data) || !isset($data['features'])) {
        return false;
    }
    $file = $store . '/history.json';
    $days = array_column(readJson($file)['days'] ?? [], null, 'date');
    $zones = [];
    $date = null;
    foreach ($data['features'] as $feature) {
        $props = $feature['properties'] ?? [];
        $top = null;
        foreach ($props['dangerRatings'] ?? [] as $rating) {
            if ((LEVELS[$rating['mainValue'] ?? ''] ?? 0) > ($top ? LEVELS[$top['mainValue']] ?? 0 : 0)) {
                $top = $rating;
            }
        }
        $polygons = thinPolygons($feature['geometry'] ?? null);
        if (!$top || !$polygons) {
            continue;
        }
        $end = strtotime($props['validTime']['endTime'] ?? '');
        $date = $date ?? localDay($end ?: $now, 'Europe/Zurich');
        $zones[] = ['level' => LEVELS[$top['mainValue']], 'sign' => SIGNS[$top['customData']['CH']['subdivision'] ?? ''] ?? '',
            'problems' => array_values(array_filter(array_column($props['avalancheProblems'] ?? [], 'problemType'))), 'polys' => $polygons];
    }
    if ($zones) {
        $days[$date] = ['date' => $date, 'zones' => $zones];
        ksort($days);
    }
    return writeJson($file, ['updated' => gmdate('c', $now), 'days' => array_slice(array_values($days), -KEEP_DAYS)]);
}
