#!/usr/bin/env python3
"""
Build the Audira Reader DEMO (static site) into demo/reader/dist for GitHub Pages.

    python3 demo/reader/build.py https://syarulyatimco.github.io/audiraaudit

It reuses the real pane (public/reader: app.js, lib.js, reader.css, icons) and the real manifest
template, swaps AUDIRA's API for demo/reader/src/js/demo.js (sample data in the browser), and
writes sample workbooks stamped with Audira* properties by the real WorkbookStamp (needs php).
Never deploy this into the AUDIRA application.
"""
import os, re, shutil, subprocess, sys

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
SRC = os.path.join(ROOT, 'demo', 'reader', 'src')
DIST = os.path.join(ROOT, 'demo', 'reader', 'dist')
DEMO_ID = '3c5e8a71-9b2d-4f0e-8c6a-7d1e2f3a4b5c'   # different from the real add-in, so both can be installed

def main():
    if len(sys.argv) != 2 or not sys.argv[1].startswith('https://'):
        sys.exit('usage: build.py https://host/path   (HTTPS base URL where dist/ will be served)')
    base = sys.argv[1].rstrip('/')
    origin = re.match(r'(https://[^/]+)', base).group(1)
    shutil.rmtree(DIST, ignore_errors=True)
    os.makedirs(os.path.join(DIST, 'reader', 'js'))
    os.makedirs(os.path.join(DIST, 'reader', 'files'))

    pub = os.path.join(ROOT, 'public', 'reader')
    shutil.copytree(os.path.join(pub, 'icons'), os.path.join(DIST, 'reader', 'icons'))
    for f in ('js/lib.js', 'js/app.js'):
        shutil.copy(os.path.join(pub, f), os.path.join(DIST, 'reader', f))
    css = open(os.path.join(pub, 'reader.css')).read() + open(os.path.join(SRC, 'demo.css')).read()
    open(os.path.join(DIST, 'reader', 'reader.css'), 'w').write(css)
    for f in ('js/demo.js', 'js/connect.js', 'connect.html'):
        shutil.copy(os.path.join(SRC, f), os.path.join(DIST, 'reader', f))

    # Task pane: the real shell, with demo.js loaded before app.js.
    open(os.path.join(DIST, 'reader', 'taskpane.html'), 'w').write(f'''<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Audira Reader (Demo)</title>
    <script src="https://appsforoffice.microsoft.com/lib/1/hosted/office.js"></script>
    <link rel="stylesheet" href="reader.css">
</head>
<body>
    <main id="app" aria-live="polite"></main>
    <script src="js/lib.js"></script>
    <script src="js/demo.js"></script>
    <script src="js/app.js"></script>
</body>
</html>
''')

    # Manifest from the real template.
    tpl = open(os.path.join(ROOT, 'resources', 'views', 'reader', 'manifest.blade.php')).read()
    xml = tpl.replace("{!! '<'.'?xml version=\"1.0\" encoding=\"UTF-8\"?>' !!}", '<?xml version="1.0" encoding="UTF-8"?>')
    xml = xml.replace('{{ $base }}', base).replace('{{ $id }}', DEMO_ID).replace('{{ $version }}', '1.1.0.0')
    xml = xml.replace('/reader/taskpane"', '/reader/taskpane.html"').replace('/reader/install"', '/index.html"')
    xml = xml.replace('<DisplayName DefaultValue="Audira Reader"/>', '<DisplayName DefaultValue="Audira Reader (Demo)"/>')
    xml = xml.replace('<Description DefaultValue="Open, edit and sign off AUDIRA audit working papers in Excel."/>',
                      '<Description DefaultValue="DEMO with sample data: try the AUDIRA panel and ribbon tab in Excel. Nothing is saved to AUDIRA."/>')
    xml = re.sub(r'<AppDomain>[^<]*</AppDomain>', f'<AppDomain>{origin}</AppDomain>', xml)
    assert '{{' not in xml and '{!!' not in xml
    open(os.path.join(DIST, 'audira-reader-demo-manifest.xml'), 'w').write(xml)

    # Sample workbooks, stamped like AUDIRA does (ADR-054).
    php = os.path.join(SRC, 'make_samples.php')
    subprocess.run(['php', php, os.path.join(DIST, 'reader', 'files'), origin], check=True, cwd=ROOT)

    # Landing page with install steps.
    page = open(os.path.join(SRC, 'index.html')).read().replace('{{MANIFEST_URL}}', base + '/audira-reader-demo-manifest.xml')
    open(os.path.join(DIST, 'index.html'), 'w').write(page)
    open(os.path.join(DIST, '.nojekyll'), 'w').write('')
    print('built', DIST)

if __name__ == '__main__':
    main()
