"""Seed and restore only the disposable keyboard fixture for a long native model list."""
from pathlib import Path
import sqlite3
import subprocess
from urllib.parse import urlsplit


def run(root, site, origin, assets, output):
    site = Path(site).resolve()
    address = urlsplit(origin)
    if (site.name != 'site' or not site.parent.name.startswith('fas-keyboard-')
            or address.scheme != 'http' or address.hostname != '127.0.0.1'):
        raise ValueError('Model finder requires the disposable loopback fixture')
    database = site / 'database/flipandstrip.db'
    if not database.is_file() or not database.resolve().is_relative_to(site):
        raise ValueError('Missing isolated inventory fixture')
    labels = ['P-23-001', 'P 23 001', 'P/23/001'] + [
        'Synthetic Model ' + str(i) for i in range(37)
    ]
    rows = [(800+i, 'Synthetic finder part ' + str(i), 'Synthetic only',
             'FIND-' + str(i), label, 'Synthetic Make') for i, label in enumerate(labels)]
    rows.append((840, 'Short synthetic item', 'Synthetic only', 'FIND-840', 'One Model', 'Short Maker'))
    ids = [row[0] for row in rows]
    placeholders = ','.join('?' for _ in ids)
    with sqlite3.connect(database) as db:
        before = db.execute('SELECT id,model,manufacturer FROM products ORDER BY id').fetchall()
        if db.execute('SELECT COUNT(*) FROM products WHERE id IN (' + placeholders + ')', ids).fetchone()[0]:
            raise ValueError('Synthetic finder IDs already in use')
        db.executemany("""INSERT INTO products(id,name,description,sku,model,manufacturer,is_active,show_on_website,
            price,category,quantity,free_shipping,images,source,created_at,updated_at)
            VALUES(?,?,?,?,?,?,1,1,100,'other',1,0,'[]','manual','2026-01-01','2026-01-01')""", rows)
    try:
        return subprocess.run(['node', str(Path(root) / 'tests/keyboard-browser/model-finder.cjs'),
                               origin, str(assets), str(output)]).returncode
    finally:
        with sqlite3.connect(database) as db:
            if db.execute('DELETE FROM products WHERE id IN (' + placeholders + ')', ids).rowcount != len(ids):
                raise RuntimeError('Unexpected finder fixture deletion count')
            if db.execute('SELECT id,model,manufacturer FROM products ORDER BY id').fetchall() != before:
                raise RuntimeError('Finder fixture did not restore original inventory')
