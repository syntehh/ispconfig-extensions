#!/usr/bin/env python3
"""Creates test archives (good and malicious) for the deploy extension tests."""
import io, os, sys, tarfile, zipfile, gzip, struct, time

out = sys.argv[1]
os.makedirs(out, exist_ok=True)

def zip_write(name, entries, flag_utf8=True):
    with zipfile.ZipFile(os.path.join(out, name), 'w', zipfile.ZIP_DEFLATED) as z:
        for e in entries:
            n, data = e
            z.writestr(n, data)

def zinfo(name, data=b'', mode=None):
    zi = zipfile.ZipInfo(name, date_time=(2024, 1, 2, 3, 4, 5))
    zi.compress_type = zipfile.ZIP_DEFLATED
    if mode is not None:
        zi.create_system = 3
        zi.external_attr = mode << 16
    return zi

# 1. GitHub-style archive with a single top level directory, Laravel-like
zip_write('github.zip', [
    ('projekt-main/', b''),
    ('projekt-main/artisan', b'#!/usr/bin/env php\n<?php echo 1;'),
    ('projekt-main/composer.json', b'{"require":{"php":">=8.2","laravel/framework":"^11.0"}}'),
    ('projekt-main/public/index.php', b'<?php echo "laravel";'),
    ('projekt-main/README.md', b'# hi'),
    ('__MACOSX/projekt-main/._README.md', b'junk'),
    ('projekt-main/.DS_Store', b'junk'),
])

# 2. plain static site at root
zip_write('static.zip', [
    ('index.html', b'<h1>Hallo</h1>'),
    ('css/site.css', b'body{}'),
    ('js/app.js', b'console.log(1)'),
])

# 3. zip slip
zip_write('slip.zip', [('../../evil.php', b'<?php system($_GET[1]);'), ('ok.txt', b'ok')])
# 4. absolute path
zip_write('absolute.zip', [('/etc/evil', b'x'), ('ok.txt', b'ok')])
# 5. backslash traversal (windows style)
zip_write('backslash.zip', [('..\\..\\evil.txt', b'x')])
# 6. symlink entry (unix mode 0120777)
with zipfile.ZipFile(os.path.join(out, 'symlink.zip'), 'w') as z:
    z.writestr(zinfo('link-to-env', b'../../web2/web/.env', 0o120777), b'../../web2/web/.env')
    z.writestr('ok.txt', b'ok')
# 7. duplicate entries
with zipfile.ZipFile(os.path.join(out, 'dup.zip'), 'w') as z:
    z.writestr('a.txt', b'1')
    import warnings
    warnings.simplefilter('ignore')
    z.writestr('a.txt', b'2')
# 8. cp437 names (no utf-8 flag): "Übersicht.html" encoded as cp437
cp = 'Übersicht ärger.html'.encode('cp437')
with open(os.path.join(out, 'cp437.zip'), 'wb') as f:
    # build a minimal zip by hand: local header + central directory without the UTF-8 flag
    data = b'<p>umlaut</p>'
    import zlib
    crc = zlib.crc32(data) & 0xffffffff
    local = struct.pack('<IHHHHHIIIHH', 0x04034b50, 20, 0, 0, 0, 0, crc, len(data), len(data), len(cp), 0) + cp + data
    central = struct.pack('<IHHHHHHIIIHHHHHII', 0x02014b50, 20, 20, 0, 0, 0, 0, crc, len(data), len(data), len(cp), 0, 0, 0, 0, 0, 0) + cp
    end = struct.pack('<IHHHHIIH', 0x06054b50, 0, 0, 1, 1, len(central), len(local), 0)
    f.write(local + central + end)

# 9. zip bomb: one big file of zeros (100 MB+ unpacked from ~100 KB)
with zipfile.ZipFile(os.path.join(out, 'bomb.zip'), 'w', zipfile.ZIP_DEFLATED) as z:
    with z.open('zeros.bin', 'w') as f:
        chunk = b'\0' * (1 << 20)
        for _ in range(150):
            f.write(chunk)

# 10. lying size: patch central + local header sizes of a file to claim 10 bytes
with zipfile.ZipFile(os.path.join(out, 'liar.zip'), 'w', zipfile.ZIP_STORED) as z:
    z.writestr('big.txt', b'A' * 5000)
raw = bytearray(open(os.path.join(out, 'liar.zip'), 'rb').read())
# local header: uncompressed size at offset 22; central dir: find signature
struct.pack_into('<I', raw, 22, 10)
cd = raw.find(b'PK\x01\x02')
struct.pack_into('<I', raw, cd + 24, 10)
open(os.path.join(out, 'liar.zip'), 'wb').write(raw)

# 11. tar.gz good, with pax long name and a top dir
def tar_write(name, members):
    with tarfile.open(os.path.join(out, name), 'w:gz', format=tarfile.PAX_FORMAT) as t:
        for m in members:
            ti, data = m
            t.addfile(ti, io.BytesIO(data) if data is not None else None)

def ti(name, data=b'', typ=tarfile.REGTYPE, link='', mode=0o644):
    i = tarfile.TarInfo(name)
    i.type = typ
    i.mode = mode
    i.mtime = 1700000000
    if typ == tarfile.REGTYPE:
        i.size = len(data)
    i.linkname = link
    return (i, data if typ == tarfile.REGTYPE else None)

longname = 'site/' + 'verylongdirectoryname/' * 8 + 'datei-mit-ümlaut.php'
tar_write('good.tar.gz', [
    ti('site/', typ=tarfile.DIRTYPE, mode=0o755),
    ti('site/wp-includes/', typ=tarfile.DIRTYPE, mode=0o755),
    ti('site/wp-includes/version.php', b'<?php $wp_version = "6.6";'),
    ti('site/wp-config-sample.php', b"<?php define('DB_NAME', 'database_name_here');"),
    ti('site/index.php', b'<?php echo "wp";', mode=0o755),
    ti(longname, b'<?php echo "long";'),
    ti('site/dump.sql', b'CREATE TABLE t (id int);'),
])
# GNU format long names
with tarfile.open(os.path.join(out, 'gnu.tar.gz'), 'w:gz', format=tarfile.GNU_FORMAT) as t:
    i, d = ti('g/' + 'x' * 150 + '.txt', b'gnu long')
    t.addfile(i, io.BytesIO(d))
tar_write('tar_symlink.tar.gz', [ti('a/', typ=tarfile.DIRTYPE), ti('a/link', typ=tarfile.SYMTYPE, link='/etc/passwd')])
tar_write('tar_hardlink.tar.gz', [ti('a.txt', b'x'), ti('b.txt', typ=tarfile.LNKTYPE, link='/etc/shadow')])
tar_write('tar_dev.tar.gz', [ti('dev', typ=tarfile.CHRTYPE)])
tar_write('tar_slip.tar.gz', [ti('../x.txt', b'x')])
tar_write('tar_abs.tar.gz', [ti('/tmp/x.txt', b'x')])
# truncated tar.gz
data = open(os.path.join(out, 'good.tar.gz'), 'rb').read()
gz = gzip.decompress(data)
open(os.path.join(out, 'truncated.tar.gz'), 'wb').write(gzip.compress(gz[:700]))
# not an archive
open(os.path.join(out, 'noarchive.zip'), 'wb').write(b'hello world, not a zip')
# file and dir with same name
zip_write('filedir.zip', [('a', b'file'), ('a/b.txt', b'x')])
# too many entries (limit set low in test)
zip_write('many.zip', [('f%d.txt' % i, b'x') for i in range(50)])
print('ok')
