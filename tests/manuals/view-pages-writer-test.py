"""Real synthetic PDF/WebP generation; never manual completeness or live acceptance."""
import importlib.util
import io
import json
import tempfile
import subprocess
from pathlib import Path
from unittest.mock import patch

import pymupdf as fitz
from PIL import Image

spec=importlib.util.spec_from_file_location('writer',Path(__file__).resolve().parents[2]/'scripts/manuals-view-pages.py')
writer=importlib.util.module_from_spec(spec);spec.loader.exec_module(writer)
checks=0


def check(value):
    global checks
    assert value
    checks+=1


def refuses(operation):
    try:operation()
    except (ValueError,FileExistsError):check(True);return
    raise AssertionError('Invalid input was accepted')


with tempfile.TemporaryDirectory(prefix='fas-raster-writer-') as folder:
    root=Path(folder).resolve();private=root/'private';web=root/'web';private.mkdir();web.mkdir()
    source=root/'fixture.pdf'
    with fitz.open() as pdf:
        p=pdf.new_page(width=800,height=1100)
        p.insert_text((60,120),'Visible workshop notes',fontsize=24)
        p.insert_text((650,1000),'OFF_CROP_HIDDEN_MARKER',fontsize=10)
        p.set_cropbox(fitz.Rect(0,0,600,900));p.set_rotation(90)
        p=pdf.new_page(width=400,height=500)
        image=Image.new('RGB',(40,50),'#b09070');buffer=io.BytesIO();image.save(buffer,format='PNG')
        p.insert_image(p.rect,stream=buffer.getvalue())
        pdf.save(source)
    original=source.read_bytes();sha=writer.digest(source)
    run=lambda **options:writer.prepare(source,options.get('private',private),web,options.get('id',7),options.get('sha',sha),options.get('budget',10_000_000))
    # Enforce that generation never asks for a native PDF text layer.
    with patch.object(fitz.Page,'get_text',side_effect=AssertionError('Native text extraction forbidden')):
        receipt=run()
    check(receipt['pages']==2)
    output=private/'view-pages'/'7'/sha;manifest=json.loads((output/'view.json').read_bytes())
    check(manifest['complete'] is True and manifest['source_sha256']==sha)
    check(sorted(p.name for p in output.iterdir())==['page-0001-1800.webp','page-0002-1800.webp','view.json'])
    check(manifest['pages'][0]['width']==1800 and manifest['pages'][0]['height']==1200)
    for row in manifest['pages']:
        path=output/f"page-{row['page']:04}-1800.webp"
        check(path.stat().st_size==row['bytes'] and writer.digest(path)==row['sha256'])
        with Image.open(path) as image:
            image.load();check(image.format=='WEBP' and image.size==(row['width'],row['height']))
    check(b'OFF_CROP_HIDDEN_MARKER' not in (output/'view.json').read_bytes())
    check(source.read_bytes()==original)
    repo=Path(__file__).resolve().parents[2]
    php=r'''require $argv[1].'/src/manuals/ManualLibrary.php';require $argv[1].'/src/manuals/ViewPages.php';$v=\FAS\Manuals\ViewPages::open($argv[2],$argv[3],7,$argv[4]);foreach([1,2] as $n)$v->pageBytes($n);echo json_encode($v->browserManifest(),JSON_THROW_ON_ERROR);'''
    projected=json.loads(subprocess.run(['php','-r',php,str(repo),str(private),str(web),sha],check=True,capture_output=True).stdout)
    check(projected=={'complete':True,'pages':[{'width':r['width'],'height':r['height']} for r in manifest['pages']]})
    refuses(run)
    refuses(lambda:run(id=8,sha='0'*64))
    refuses(lambda:run(id=8,budget=100))
    check(not (private/'view-pages'/'8'/sha).exists())
    check(not list((private/'view-pages'/'8').glob('.*')))
    refuses(lambda:run(private=web,id=9))
    with patch.object(writer.shutil,'disk_usage',return_value=type('Usage',(),{'free':writer.RESERVE})()):
        refuses(lambda:run(id=9))
    # Diagnostics emitted after a pixmap still abort the entire set and remove staging.
    with patch.object(writer.fitz.TOOLS,'mupdf_warnings',side_effect=['','','synthetic decoder warning']):
        refuses(lambda:run(id=10))
    check(not (private/'view-pages'/'10'/sha).exists() and not list((private/'view-pages'/'10').glob('.*')))
    annotated=root/'annotated.pdf'
    with fitz.open() as pdf:
        pdf.new_page().add_text_annot((100,100),'Manual review required');pdf.save(annotated)
    refuses(lambda:writer.prepare(annotated,private,web,11,writer.digest(annotated),10_000_000))
    check(not list((private/'view-pages'/'11').glob('*')) and not list((private/'view-pages'/'11').glob('.*')))
    check(source.read_bytes()==original)
print(f'{checks} real synthetic writer checks passed; actual content/legibility and hosting remain separate.')
