"""Packs the folder neu/ into one file, install.php, that unpacks the app on the web server."""
import base64, datetime, gzip, pathlib, zoneinfo

root = pathlib.Path(__file__).resolve().parent.parent
app = root / "neu"
files = sorted(p for p in app.rglob("*") if p.is_file() and not (p.parent.name == "store" and p.name != ".htaccess"))
rows = ",\n".join("'%s' => '%s'" % (p.relative_to(app).as_posix(), base64.b64encode(gzip.compress(p.read_bytes(), 9, mtime=0)).decode()) for p in files)
version = datetime.datetime.now(zoneinfo.ZoneInfo("Europe/Berlin")).strftime("%d.%m.%Y, %H:%M")
page = (root / "installer/page.php").read_text(encoding="utf8").replace("{{VERSION}}", version).replace("/*{{FILES}}*/", rows)
(root / "installer/install.php").write_text(page, encoding="utf8")
print(version, len(files), "files", round(len(page) / 1e6, 2), "MB")
