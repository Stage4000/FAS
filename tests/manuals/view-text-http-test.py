"""Actual PHP routes + SQLite, synthetic reviewed text only. No production assets."""
import base64
import hashlib
import http.client
import urllib.parse
import json
import os
import shutil
import socket
import subprocess
import tempfile
import time
import sys
import io
from pathlib import Path

REPO = Path(__file__).resolve().parents[2]
PHP = os.environ.get('FAS_TEST_PHP') or shutil.which('php')
IMAGE = base64.b64decode('UklGRjAAAABXRUJQVlA4ICQAAACwAgCdASoQABgAPm0skUWkIqGYBABABsS0gAA9kAAA/vshgAA=')
SHA = hashlib.sha256(b'Synthetic original, never public').hexdigest()
SEED = r'''<?php
require $argv[1].'/src/manuals/bootstrap.php';
$db=manualsDatabase();$r=new \FAS\Manuals\ManualLibrary($db,static fn()=>true);
if($argv[2]==='seed'){
 \FAS\Manuals\ManualLibrary::install($db);
 $m=array_replace(\FAS\Manuals\ManualLibrary::blank(),['title'=>'Synthetic reviewed book','manufacturer'=>'Fixture','rights'=>'cleared','rights_note'=>'synthetic only','reviewed'=>true]);
 $book=$r->create($m,['key'=>str_repeat('a',48).'.pdf','bytes'=>1024,'sha256'=>$argv[3]],1,str_repeat('a',48));
 $r->save($book['id'],$book['revision'],$m,'publish',1);
}else{$m=$r->getAdmin(1,1);$d=$m['draft'];$d['reviewed']=true;
 if($argv[2]==='public-inquiry'){$d['manufacturer']='Fixture & Co';$d['model']='X/44 <test>'; $r->save(1,$m['revision'],$d,'publish',1);}
 elseif($argv[2]==='known-multiple'){$d['manufacturer']='Kawasaki';$d['model']='KX85, KX100'; $r->save(1,$m['revision'],$d,'publish',1);}
 elseif($argv[2]==='unknown-multiple'){$d['manufacturer']='Fixture';$d['model']='X/44, Y-55'; $r->save(1,$m['revision'],$d,'publish',1);}
 elseif($argv[2]==='single-model'){$d['manufacturer']='BMW';$d['model']='R 1200 GS'; $r->save(1,$m['revision'],$d,'publish',1);}
 elseif($argv[2]==='private-inquiry'){$d['manufacturer']='PRIVATE-DRAFT';$d['model']='PRIVATE-MODEL'; $r->save(1,$m['revision'],$d,'draft',1);}
 else{$r->save(1,$m['revision'],$d,$argv[2],1);}}

'''


def run():
    serve = '--serve' in sys.argv
    if not PHP:
        raise RuntimeError('PHP 8.3+ with pdo_sqlite/mbstring is required')
    subprocess.run([PHP, '-r', 'exit(PHP_VERSION_ID>=80300&&extension_loaded("pdo_sqlite")&&extension_loaded("mbstring")?0:1);'], check=True)
    checks = 0
    with tempfile.TemporaryDirectory(prefix='fas-view-text-http-') as folder:
        root = Path(folder)
        site, private = root/'site', root/'private'
        private.mkdir()
        routes = ['src/manuals/ManualLibrary.php', 'src/manuals/ManualByteRange.php', 'src/manuals/bootstrap.php',
                  'src/manuals/ViewPages.php', 'src/manuals/ReviewedViewText.php', 'src/manuals/MachineViewSearch.php', 'src/manuals/view-http.php',
                  'src/config/Database.php', 'manuals/index.php', 'manuals/view.php', 'manuals/file.php',
                  'manuals/page.php', 'manuals/view-manifest.php', 'manuals/text.php', 'includes/manual-reader.php',
                  'scripts/manuals-reviewed-text.php']
        for rel in routes:
            dest=site/rel
            dest.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(REPO/rel, dest)
        (site/'src/config/config.php').write_text("<?php $p=__DIR__.'/../../../private';return ['database'=>['path'=>$p.'/db.sqlite'],'manuals'=>json_decode(file_get_contents($p.'/config.json'),true,12,JSON_THROW_ON_ERROR)];")
        (site/'includes/header.php').write_text('<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><?php echo $extraHeadMeta??""; ?></head><body>')
        (site/'includes/footer.php').write_text('</body></html>')
        (private/'db.sqlite').touch()
        seed=root/'seed.php'
        seed.write_text(SEED)

        def flags(public=True, pages=True):
            (private/'config.json').write_text(json.dumps({'public_enabled':public,'view_pages_enabled':pages,'storage_path':str(private)}))

        def change(action):
            subprocess.run([PHP,str(seed),str(site),action,SHA],check=True,capture_output=True)

        flags();change('seed')
        view=private/'view-pages'/'1'/SHA
        view.mkdir(parents=True)
        page_bytes = [IMAGE] * 3
        width,height=16,24
        if serve:
            # Hand-authored synthetic pixels/text parity control, never real manual OCR.
            from PIL import Image, ImageDraw, ImageFont
            width,height=800,1100
            try:
                font=ImageFont.truetype('DejaVuSans.ttf',32)
            except OSError:
                font=ImageFont.truetype('C:/Windows/Fonts/arial.ttf',32)
            page_bytes=[]
            for title in ['Visible workshop notes.', 'Torque specification\nvalue 25 N·m.', 'Unapproved scan']:
                image=Image.new('RGB',(width,height),'#fffaf0')
                ImageDraw.Draw(image).multiline_text((60,120),title,font=font,fill='#14222b',spacing=20)
                buffer=io.BytesIO();image.save(buffer,format='WEBP',lossless=True);page_bytes.append(buffer.getvalue())
            for rel in ['public/js/manual-reader.mjs','public/js/manual-reader-loader.mjs','public/js/manual-view-source.mjs','public/css/manuals.css']:
                dest=site/rel;dest.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(REPO/rel,dest)
        images=[{'page':i,'width':width,'height':height,'bytes':len(page_bytes[i-1]),'sha256':hashlib.sha256(page_bytes[i-1]).hexdigest()} for i in range(1,4)]
        for row in images:
            (view/f"page-{row['page']:04}-1800.webp").write_bytes(page_bytes[row['page']-1])
        digest=hashlib.sha256(''.join(f"{r['page']}:{r['width']}:{r['height']}:{r['bytes']}:{r['sha256']}\n" for r in images).encode()).hexdigest()
        bundle={'version':1,'manual_id':1,'source_sha256':SHA,'image_set_sha256':digest,
                'approval':'reviewed-raster-ocr-v1','approval_reference':'synthetic authorization fixture, not actual OCR/parity proof',
                'pages':[{'page':i,'image_sha256':images[i-1]['sha256'],'ocr_approved':i!=3,
                          'text':('Visible workshop notes.' if i==1 else 'Torque specification\nvalue 25 N·m.') if i!=3 else None,
                          'native_pdf_text':'OFF_CROP_HIDDEN_MARKER'} for i in range(1,4)],
                'outline':[{'approved':True,'page':2,'title':'Workshop section','url':'https://example.invalid/private-original.pdf'}]}
        raw=json.dumps(bundle,separators=(',',':')).encode()
        text_path=view/'reviewed-text.json';text_path.write_bytes(raw)
        receipt={'version':1,'complete':True,'manual_id':1,'source_sha256':SHA,'total_pages':3,'pages':images,
                 'reviewed_text_sha256':hashlib.sha256(raw).hexdigest()}
        manifest_path=view/'view.json'
        manifest_path.write_text(json.dumps(receipt))
        # Real CLI install: validates image bytes, backs up the old receipt,
        # activates last, and exact repeat performs no replacement.
        review_input=private/'review-input.json';review_input.write_bytes(raw)
        installer=[PHP,str(site/'scripts/manuals-reviewed-text.php'),'1',str(review_input)]
        receipt.pop('reviewed_text_sha256')
        manifest_path.write_text(json.dumps(receipt))
        previous=manifest_path.read_bytes()
        before_first={p.name:p.stat().st_mtime_ns for p in view.iterdir()}
        assert subprocess.run(installer+['--expected-current-sha='+hashlib.sha256(raw).hexdigest()],capture_output=True).returncode!=0
        assert manifest_path.read_bytes()==previous and text_path.read_bytes()==raw
        after_first={p.name:p.stat().st_mtime_ns for p in view.iterdir()}
        assert set(after_first)-set(before_first)<={'.reviewed-text-install.lock'}
        assert {name:after_first[name] for name in before_first}==before_first
        checks+=3
        result=subprocess.run(installer,check=True,capture_output=True,text=True)
        installed=json.loads(result.stdout)
        assert installed['unchanged'] is False
        backup=view/installed['backup']
        assert (backup/'view.json').read_bytes()==previous
        assert (backup/'reviewed-text.json').read_bytes()==raw
        assert json.loads(manifest_path.read_bytes())['reviewed_text_sha256']==hashlib.sha256(raw).hexdigest()
        before_repeat={p.name:p.stat().st_mtime_ns for p in view.iterdir()}
        assert json.loads(subprocess.run(installer,check=True,capture_output=True,text=True).stdout)['unchanged'] is True
        assert {p.name:p.stat().st_mtime_ns for p in view.iterdir()}==before_repeat
        review_input.write_bytes(raw+b'broken')
        assert subprocess.run(installer,capture_output=True).returncode!=0
        review_input.write_bytes(raw)
        image_path=view/'page-0001-1800.webp';valid_image=image_path.read_bytes()
        image_path.write_bytes(valid_image[:-1]+b'!')
        assert subprocess.run(installer,capture_output=True).returncode!=0
        image_path.write_bytes(valid_image)
        assert {p.name:p.stat().st_mtime_ns for p in view.iterdir() if p!=image_path}=={k:v for k,v in before_repeat.items() if k!=image_path.name}
        checks+=9
        # The offline candidate is deliberately not a reviewed install contract.
        # Even a correct active CAS and exact page hashes cannot turn OCR into approval.
        before_candidate={p.name:p.stat().st_mtime_ns for p in view.iterdir()}
        active_manifest=manifest_path.read_bytes()
        unreviewed={'candidate_schema':'fas-raster-ocr-candidate-v1','state':'unreviewed','review_required':True,
                   'manual_id':1,'source_sha256':SHA,'image_set_sha256':digest,
                   'source_manifest_sha256':hashlib.sha256(active_manifest).hexdigest(),
                   'active_reviewed_text_sha256':hashlib.sha256(raw).hexdigest(),'total_pages':3,
                   'batch':{'first':1,'last':1},'engine':{'version':'tesseract 5.5.0','language':'eng','page_segmentation_mode':3},
                   'pages':[{'page':1,'image_sha256':images[0]['sha256'],'status':'candidate','candidate_text':'Unreviewed candidate'}]}
        review_input.write_text(json.dumps(unreviewed))
        assert subprocess.run(installer+['--expected-current-sha='+hashlib.sha256(raw).hexdigest()],capture_output=True).returncode!=0
        assert manifest_path.read_bytes()==active_manifest and text_path.read_bytes()==raw
        assert {p.name:p.stat().st_mtime_ns for p in view.iterdir()}==before_candidate
        review_input.write_bytes(raw)
        checks+=3
        # Two separately reviewed batches may start from the same active receipt.
        # Serial lock acquisition alone must not permit the stale batch to erase
        # the first batch's reviewed strings, approved blank or section labels.
        if not serve:
            sha=lambda data:hashlib.sha256(data).hexdigest()
            lease=lambda digest:'--expected-current-sha='+digest
            state=lambda: (manifest_path.read_bytes(),text_path.read_bytes(),
                {x.name:(x.stat().st_size,x.stat().st_mtime_ns) for x in view.iterdir()})
            batch_b=json.loads(raw)
            batch_b['pages'][2]['ocr_approved']=True
            batch_b['pages'][2]['text']=''
            batch_b['outline'].append({'approved':True,'page':3,'title':'Reviewed additional section'})
            raw_b=json.dumps(batch_b,separators=(',',':')).encode()
            batch_c=json.loads(raw)
            batch_c['pages'][0]['text']='Explicitly reviewed corrected text.'
            raw_c=json.dumps(batch_c,separators=(',',':')).encode()
            def reject_replacement(data, extra=()):
                nonlocal checks
                review_input.write_bytes(data)
                before=state()
                result=subprocess.run(installer+list(extra),capture_output=True,text=True)
                assert result.returncode!=0,'Unleased or stale reviewed-text replacement was accepted'
                assert state()==before,'Rejected reviewed-text replacement touched active bytes or directory artifacts'
                checks+=2
            reject_replacement(raw_b)
            reject_replacement(raw_b,('invalid-lease',))
            reject_replacement(raw_b,(lease('0'*64),))
            review_input.write_bytes(raw_b)
            installed_b=json.loads(subprocess.run(installer+[lease(sha(raw))],check=True,capture_output=True,text=True).stdout)
            assert installed_b['unchanged'] is False and installed_b['sha256']==sha(raw_b)
            assert json.loads(manifest_path.read_bytes())['reviewed_text_sha256']==sha(raw_b) and text_path.read_bytes()==raw_b
            assert (view/installed_b['backup']/'reviewed-text.json').read_bytes()==raw
            checks+=3
            reject_replacement(raw_c,(lease(sha(raw)),))
            reject_replacement(raw)
            reject_replacement(raw_b,(lease(sha(raw)),))
            before_repeat_b=state()
            review_input.write_bytes(raw_b)
            assert json.loads(subprocess.run(installer+[lease(sha(raw_b))],check=True,capture_output=True,text=True).stdout)['unchanged'] is True
            assert state()==before_repeat_b
            checks+=2
            # A malformed or unauthenticated current sidecar is not repaired
            # implicitly by supplying its old manifest hash.
            text_path.write_bytes(raw_b+b'corrupt')
            reject_replacement(raw_c,(lease(sha(raw_b)),))
            text_path.write_bytes(raw_b)
            valid_receipt=manifest_path.read_bytes()
            malformed=json.loads(valid_receipt);malformed['reviewed_text_sha256']=None
            manifest_path.write_text(json.dumps(malformed))
            reject_replacement(raw_c)
            manifest_path.write_bytes(valid_receipt)
            # An explicit correction against the actual reviewed revision is
            # supported; the hash guard is not a prohibition on approved edits.
            review_input.write_bytes(raw_c)
            installed_c=json.loads(subprocess.run(installer+[lease(sha(raw_b))],check=True,capture_output=True,text=True).stdout)
            assert installed_c['unchanged'] is False and text_path.read_bytes()==raw_c
            assert (view/installed_c['backup']/'reviewed-text.json').read_bytes()==raw_b
            assert json.loads(manifest_path.read_bytes())['reviewed_text_sha256']==sha(raw_c)
            checks+=3
            review_input.write_bytes(raw)
            restored_a=json.loads(subprocess.run(installer+[lease(sha(raw_c))],check=True,capture_output=True,text=True).stdout)
            assert restored_a['sha256']==sha(raw) and text_path.read_bytes()==raw
            assert json.loads(manifest_path.read_bytes())['reviewed_text_sha256']==sha(raw)
            checks+=2
        with socket.socket() as probe:
            probe.bind(('127.0.0.1',0));port=probe.getsockname()[1]
        log=(root/'php.log').open('wb')
        server=subprocess.Popen([PHP,'-d','display_errors=0','-S',f'127.0.0.1:{port}','-t',str(site)],stdout=log,stderr=log)
        try:
            for _ in range(50):
                if server.poll() is not None:raise RuntimeError('Fixture server stopped')
                try:
                    with socket.create_connection(('127.0.0.1',port),.2):break
                except OSError:time.sleep(.1)
            else:raise RuntimeError('Fixture server did not start')

            def request(path,status=200,method='GET',json_body=True):
                nonlocal checks
                c=http.client.HTTPConnection('127.0.0.1',port,timeout=5)
                c.request(method,path);r=c.getresponse();body=r.read(262145)
                assert r.status==status,(method,path,r.status,status)
                assert 'no-store' in r.getheader('Cache-Control','')
                assert not r.getheader('Location')
                assert b'OFF_CROP_HIDDEN_MARKER' not in body and b'private-original.pdf' not in body
                assert b'%PDF-' not in body
                if method=='HEAD':assert body==b''
                if path!='/manuals/file.php?id=1':
                    assert r.getheader('Expires')=='Thu, 01 Jan 1970 00:00:00 GMT'
                if status==200 and json_body and method!='HEAD':
                    assert r.getheader('Content-Type','').startswith('application/json')
                    result=json.loads(body)
                else:result=body
                checks+=1;c.close();return result

            page='/manuals/text.php?id=1&page=2'
            search='/manuals/text.php?id=1&q=TORQUE%20specification%20value'
            outline='/manuals/text.php?id=1&outline=1'
            for _ in range(2):
                assert request(page)=={'page':2,'text':'Torque specification\nvalue 25 N·m.'}
                assert request(search)['matches'][0]['page']==2
                assert request(outline)=={'outline':[{'page':2,'title':'Workshop section'}]}
            assert request('/manuals/text.php?id=1&page=3')['text']==''
            assert request('/manuals/text.php?id=1&q=OFF_CROP_HIDDEN_MARKER')['matches']==[]
            caps=request('/manuals/view-manifest.php?id=1')
            assert caps['text_available'] is True and caps['outline_available'] is True
            html=request('/manuals/view.php?id=1',json_body=False)
            assert b'hidden inert class="manual-text"' not in html and b'Download PDF' not in html
            assert b'Find a word or part number in this manual' in html
            assert b'Search reviewed pages only' in html
            assert b'id="manual-inventory-search"' not in html,'Missing published model must not invent a search'
            checks+=1
            change('public-inquiry')
            html=request('/manuals/view.php?id=1',json_body=False)
            from html.parser import HTMLParser
            class Inquiry(HTMLParser):
                def __init__(self,source):
                    super().__init__();self.links=[];self.feed(source.decode())
                def handle_starttag(self,tag,attrs):
                    attrs=dict(attrs)
                    if tag=='a' and (attrs.get('id')=='manual-inventory-search' or attrs.get('id','').startswith('manual-inventory-search-')):self.links.append(attrs)
            links=Inquiry(html).links
            assert len(links)==1,'Published manufacturer/model requires native keyword CTA'
            u=urllib.parse.urlsplit(links[0]['href'])
            assert u.path=='/products' and not u.scheme and not u.netloc and urllib.parse.parse_qs(u.query)=={'search':['Fixture & Co X/44 <test>']}
            assert 'download' not in links[0] and b'Search parts by keyword' in html and b'not a fitment guarantee' in html
            assert b'X/44 <test>' not in html and b'PRIVATE-DRAFT' not in html
            checks+=4
            change('private-inquiry')
            html=request('/manuals/view.php?id=1',json_body=False)
            assert b'PRIVATE-DRAFT' not in html and b'PRIVATE-MODEL' not in html and Inquiry(html).links==links
            checks+=1
            # A reviewed multi-model publication should not make a buyer require
            # every model token in a single ranked catalog query.
            change('known-multiple')
            multi_html=request('/manuals/view.php?id=1',json_body=False)
            multi=Inquiry(multi_html).links
            assert len(multi)==2,'Known Kawasaki published model pair needs two independent keyword links'
            assert len({a['id'] for a in multi})==2
            assert all('download' not in a for a in multi)
            targets=[urllib.parse.urlsplit(a['href']) for a in multi]
            assert all(t.path=='/products' and not t.scheme and not t.netloc for t in targets)
            assert [urllib.parse.parse_qs(t.query) for t in targets]==[{'search':['Kawasaki KX85']},{'search':['Kawasaki KX100']}]
            assert b'Search KX85 parts' in multi_html and b'Search KX100 parts' in multi_html
            assert b'not a fitment guarantee' in multi_html
            checks+=7
            change('private-inquiry')
            private_html=request('/manuals/view.php?id=1',json_body=False)
            assert Inquiry(private_html).links==multi and b'PRIVATE-DRAFT' not in private_html
            checks+=1
            for action,expected in [('unknown-multiple','Fixture X/44, Y-55'),('single-model','BMW R 1200 GS')]:
                change(action)
                specific=Inquiry(request('/manuals/view.php?id=1',json_body=False)).links
                assert len(specific)==1
                target=urllib.parse.urlsplit(specific[0]['href'])
                assert target.path=='/products' and urllib.parse.parse_qs(target.query)=={'search':[expected]}
                checks+=2
            # Retain the original isolated browser fixture metadata and guards.
            change('public-inquiry')
            cover_html=request('/manuals/view.php?id=1',json_body=False)
            assert b'data-branded-cover="true"' in cover_html and b'data-cover hidden' in cover_html
            assert b'Fixture &amp; Co' in cover_html and b'X/44 &lt;test&gt;' in cover_html
            assert b'WORKSHOP REFERENCE / PDF' in cover_html and b'data-cover-open disabled' in cover_html
            assert b'data-pdf-url' not in cover_html and b'data-cover-nav' in cover_html
            checks+=4
            if not serve:
                machine_path=view/'machine-search.json'
                machine={'version':1,'state':'unreviewed-machine-navigation','manual_id':1,'source_sha256':SHA,
                         'view_manifest_sha256':hashlib.sha256(manifest_path.read_bytes()).hexdigest(),'image_set_sha256':digest,
                         'pages':[{'page':i,'image_sha256':images[i-1]['sha256'],
                                   'candidate_text':'Machine only synthetic marker <script>' if i==3 else None} for i in range(1,4)]}
                machine_raw=json.dumps(machine).encode();machine_path.write_bytes(machine_raw)
                machine_route='/manuals/view.php?id=1&machine_q=machine%20only'
                assert b'Find pages using machine-generated text' not in request(machine_route,json_body=False)
                def machine_flags(sha,public=True):
                    flags(public,True)
                    cfg=json.loads((private/'config.json').read_text())
                    cfg['machine_search_receipts']={'1':sha}
                    (private/'config.json').write_text(json.dumps(cfg))
                machine_flags(hashlib.sha256(machine_raw).hexdigest())
                result=request(machine_route,json_body=False)
                assert b'Unreviewed OCR' in result and b'Open page 3' in result and b'Machine only synthetic marker' not in result
                assert request('/manuals/text.php?id=1&q=machine%20only')['matches']==[]
                assert request('/manuals/text.php?id=1&page=3')['text']==''
                assert b'Enter between 2 and 100 characters' in request('/manuals/view.php?id=1&machine_q%5B%5D=x',json_body=False)
                machine_path.write_bytes(machine_raw+b' ')
                assert b'Find pages using machine-generated text' not in request(machine_route,json_body=False)
                machine_path.write_bytes(machine_raw)
                machine_flags(hashlib.sha256(machine_raw).hexdigest(),False)
                request(machine_route,404,json_body=False)
                flags()
            if serve:
                print(json.dumps({'url':f'http://127.0.0.1:{port}/manuals/view.php?id=1','root':str(root),'mode':'synthetic visible pixel/text fixture'}),flush=True)
                for command in sys.stdin:
                    command=command.strip()
                    if command=='withdraw':change('withdraw')
                    elif command=='flag-off':flags(False,True)
                    elif command=='quit':break
                    else:raise ValueError('Unknown fixture command')
                    print('Applied '+command,flush=True)
                return
            request(page,method='HEAD');request(search,method='HEAD')
            for bad in ['/manuals/text.php?id=1','/manuals/text.php?id=1&page[]=2','/manuals/text.php?id=1&page=4',
                        '/manuals/text.php?id=1&q[]=x','/manuals/text.php?id=1&q=',
                        '/manuals/text.php?id=1&q='+('x'*101),'/manuals/text.php?id=1&page=2&q=x',
                        '/manuals/text.php?id=1&outline=2']:
                request(bad,404)
            request(page,405,'POST')
            request('/manuals/file.php?id=1',404)
            # Valid view-only sidecar: all unapproved pages have null text, no
            # invented searchable content; public images and cover stay usable.
            active_receipt=manifest_path.read_bytes()
            view_only=json.loads(raw)
            for entry in view_only['pages']:
                entry['ocr_approved']=False
                entry['text']=None
            view_only['outline']=[]
            view_only_text=json.dumps(view_only,separators=(',',':')).encode()
            view_only_receipt=json.loads(active_receipt)
            view_only_receipt['reviewed_text_sha256']=hashlib.sha256(view_only_text).hexdigest()
            text_path.write_bytes(view_only_text)
            manifest_path.write_text(json.dumps(view_only_receipt))
            empty_caps=request('/manuals/view-manifest.php?id=1')
            assert not empty_caps.get('text_available',False) and not empty_caps.get('outline_available',False)
            empty_view=request('/manuals/view.php?id=1',json_body=False)
            assert b'Reviewed text search unavailable' in empty_view and b'reviewed text has not been prepared' in empty_view
            assert b'hidden inert class="manual-text"' in empty_view and b'hidden inert class="manual-search"' in empty_view
            assert b'data-cover hidden' in empty_view and b'data-pdf-url' not in empty_view
            assert request(search)['matches']==[] and request(page)['text']==''
            request('/manuals/page.php?id=1&page=1&size=1800',json_body=False)
            text_path.write_bytes(raw)
            manifest_path.write_bytes(active_receipt)
            checks+=5
            text_path.write_bytes(raw+b' ')
            request(page,404)
            assert 'text_available' not in request('/manuals/view-manifest.php?id=1')
            request('/manuals/page.php?id=1&page=1&size=1800',json_body=False)
            text_path.write_bytes(raw)
            for public,pages in [(False,True),(True,False),(False,False)]:
                flags(public,pages)
                for route in [page,search,outline]:request(route,404)
            flags();change('withdraw')
            assert b'manual-inventory-search' not in request('/manuals/view.php?id=1',404,json_body=False)
            for route in [page,search,outline]:
                request(route,404);request(route,404,'HEAD')
            assert text_path.read_bytes()==raw,'Read paths modified the reviewed source'
        finally:
            server.terminate()
            try:server.wait(timeout=3)
            except subprocess.TimeoutExpired:server.kill();server.wait()
            log.close()
    print(f'{checks} real PHP text/search HTTP checks passed; synthetic authorization only, not OCR/browser/CDN acceptance.')


if __name__=='__main__':run()
