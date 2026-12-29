"""Build the hosting ZIP from tracked application files and the locked Composer install."""
import hashlib
import json
from pathlib import Path
import re
import subprocess
import sys
import zipfile


# Review config template edits explicitly. Never pack configured installations.
TEMPLATES = {
    'config.php': 'b3c1142a7ddeaeeca83de707985f905d13b8805382c339d1a3b1fcdd86d41df1',
    'vpnbot/Default/config.php': 'fb7b69a908a631d82de89270dd907ecfd8c41bfdd75aca057e3a98be7e6584d6',
}
REQUIRED = {
    *TEMPLATES, 'composer.lock', 'vendor/autoload.php', 'index.php', 'install/index.php',
    'version', 'app/index.php', 'cronbot/run.php', 'db/bootstrap.php', 'storage/.htaccess',
    'storage/cache/.htaccess', 'panel/login.php',
}


def packages(path):
    return {p['name']: (p['version'], p['dist']['reference'])
            for p in json.loads(Path(path).read_text())['packages']}


def bundle_files():
    tracked = subprocess.check_output(['git', 'ls-files', '-z']).decode().split('\0')
    files = set()
    for name in tracked:
        if not name or name.startswith(('.github/', 'tests/', 'docs/')) or name in {
            '.gitignore', 'install.sh', 'RELEASE_NOTES.md',
        }:
            continue
        path = Path(name)
        if name.startswith(('vendor/', 'lang/override/')) or (
            name.startswith(('storage/', 'install/state/')) and path.name not in {'.htaccess', '.gitignore'}
        ) or (name.startswith('vpnbot/') and path.parts[1] not in {'Default', 'update', 'index.php', '.htaccess'}):
            raise ValueError(f'Unexpected runtime file: {name}')
        if path.suffix not in {'.php', '.js', '.css', '.html', '.woff', '.woff2', '.jpg'} and (
            path.name not in {'.htaccess', 'version'} and name not in {
                'composer.json', 'composer.lock', 'README.md', 'LICENSE', 'install/state/.gitignore',
                'vpnbot/Default/text.json', 'vpnbot/update/text.json',
            }
        ):
            raise ValueError(f'Unexpected hosting file: {name}')
        files.add(name)

    locked = packages('composer.lock')
    if packages('vendor/composer/installed.json') != locked:
        raise ValueError('Composer packages differ from the lock file')
    allowed = {'vendor/composer', *('vendor/' + name for name in locked)}
    for path in Path('vendor').rglob('*'):
        if path.is_symlink():
            raise ValueError('Vendor symlinks are not allowed')
        if path.is_file():
            if path.as_posix() != 'vendor/autoload.php' and not any(
                path.is_relative_to(prefix) for prefix in allowed
            ):
                raise ValueError(f'Unexpected vendor file: {path}')
            files.add(path.as_posix())
    if not REQUIRED <= files:
        raise ValueError('Missing required hosting files')
    return files


def build(out):
    version = Path('version').read_text().rstrip('\n')
    if version not in {'0.9.8.1', '0.9.8.2'} and not re.fullmatch(r'[0-9]+\.[0-9]+\.[0-9]+', version):
        raise ValueError('Invalid release version')
    files = bundle_files()
    out.mkdir(exist_ok=True)
    target = out / f'mirza-pro-host-{version}.zip'
    with zipfile.ZipFile(target, 'x', zipfile.ZIP_DEFLATED) as archive:
        for name in sorted(files):
            path = Path(name)
            if path.is_symlink() or not path.is_file() or path.resolve() != Path.cwd() / path:
                raise ValueError(f'Unsafe source path: {name}')
            data = path.read_bytes()
            if name in TEMPLATES and hashlib.sha256(data).hexdigest() != TEMPLATES[name]:
                raise ValueError(f'Unreviewed config template: {name}')
            # Stable metadata keeps repeat builds identical and files readable by PHP-FPM.
            entry = zipfile.ZipInfo(name)
            entry.external_attr = 0o100644 << 16
            archive.writestr(entry, data, compress_type=zipfile.ZIP_DEFLATED)
    with zipfile.ZipFile(target) as archive:
        if archive.testzip() is not None or set(archive.namelist()) != files:
            raise ValueError('ZIP integrity check failed')
    digest = hashlib.sha256(target.read_bytes()).hexdigest()
    target.with_suffix('.zip.sha256').write_text(f'{digest}  {target.name}\n')
    print(f'Verified {target.name} ({len(files)} files)')


if __name__ == '__main__':
    build(Path(sys.argv[1]))
