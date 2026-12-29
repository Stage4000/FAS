"""Synthetic exact-source machine-only navigation preparation acceptance."""
import hashlib
import importlib.util
import io
import json
import tempfile
from pathlib import Path
from PIL import Image

ROOT=Path(__file__).resolve().parents[2]
spec=importlib.util.spec_from_file_location('machine',ROOT/'scripts/manuals-machine-search.py')
machine=importlib.util.module_from_spec(spec)
spec.loader.exec_module(machine)
ocr=machine.ocr
source=hashlib.sha256(b'synthetic book identity').hexdigest()
with tempfile.TemporaryDirectory() as temp:
    private,web,candidates,out=[Path(temp)/name for name in ['private','web','candidates','out']]
    for root in [private,web,candidates,out]:
        root.mkdir(mode=0o700)
    raster=private/'view-pages'/'7'/source
    raster.mkdir(parents=True)
    rows=[]
    for i in (1,2,3):
        f=io.BytesIO()
        Image.new('RGB',(240,360),(i,255,255)).save(f,'WEBP',lossless=True)
        raw=f.getvalue()
        (raster/f'page-{i:04}-1800.webp').write_bytes(raw)
        rows.append(dict(page=i,width=240,height=360,bytes=len(raw),sha256=ocr.digest(raw)))
    manifest=raster/'view.json'
    manifest.write_text(json.dumps(dict(version=1,complete=True,manual_id=7,source_sha256=source,total_pages=3,pages=rows)))
    original=manifest.read_bytes()
    def gen(first,last,values):
        values=iter(values)
        return ocr.prepare(private,web,candidates,7,source,first,last,'eng',30,500000,
                           engine_factory=lambda *_:('tesseract 5.5.0',lambda png:next(values).encode()))['candidate_file']
    a=gen(1,2,['Synthetic match','']);b=gen(3,3,['Second synthetic match'])
    def run(names):
        return machine.prepare(private,web,candidates,out,7,source,names)
    def rejects(names):
        try:run(names)
        except (ValueError,OSError):pass
        else:raise AssertionError('Unsafe source accepted')
    rejects([a])
    rejects([a,a,b])
    assert not list(out.iterdir())
    manifest.write_bytes(original+b' ')
    rejects([a,b])
    manifest.write_bytes(original)
    p=raster/'page-0003-1800.webp';safe=p.read_bytes();p.write_bytes(safe[:-1]+b'!')
    rejects([a,b]);p.write_bytes(safe)
    assert not list(out.iterdir())
    receipt=run([a,b]);path=out/receipt['filename'];raw=path.read_bytes();index=json.loads(raw)
    assert receipt['candidate_pages']==3 and receipt['searchable_pages']==2 and ocr.digest(raw)==receipt['sha256']
    assert index['state']=='unreviewed-machine-navigation' and index['pages'][1]['candidate_text'] is None
    assert index['view_manifest_sha256']==ocr.digest(original)
    assert manifest.read_bytes()==original and p.read_bytes()==safe
    rejects([a,b]);assert path.read_bytes()==raw
print('8 synthetic machine navigation preparation and refusal checks passed')
