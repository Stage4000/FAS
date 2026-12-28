#!/usr/bin/env python3
import importlib.util
import json
from pathlib import Path
import subprocess
import sys
import copy
import itertools

root=Path(__file__).resolve().parents[2]
script=root/'scripts/manuals-intake-capacity.py'
spec=importlib.util.spec_from_file_location('capacity',script);m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)
checks=0

def check(value):
    global checks
    assert value;checks+=1

def report(sizes):
    files=[{'path':f'mfg/manual-{i}.pdf','status':'candidate','bytes':n,'sha256':'a'*64} for i,n in enumerate(sizes)]
    return {'version':1,'complete':True,'errors':[],'files':files,'candidate_count':len(files),'candidate_bytes':sum(sizes)}

def reject(r,**kwargs):
    try:m.plan(r,**dict(capacity=10000,used=0,reserve=0,**kwargs))
    except ValueError:check(True)
    else:raise AssertionError('invalid report accepted')

r=report([10,30,20]);p=m.plan(r,90,10,5,batch_bytes=35)
check(p['additional_stored_bytes']==60)
check(p['final_used_bytes']==70)
check(p['peak_used_bytes']==80)
check(p['required_capacity_with_reserve']==85)
check(p['capacity_shortfall_bytes']==0 and p['candidate_plan_fits'])
check([x['transfer_bytes'] for x in p['batches']]==[30,30])
check(p['batches'][0]['files'][0]['bytes']==30)
check(r==report([10,30,20]))
check(m.plan(r,85,10,5)['candidate_plan_fits'])
check(m.plan(r,84,10,5)['capacity_shortfall_bytes']==1)
check(not m.plan(r,84,10,5)['candidate_plan_fits'])
check(m.plan(report([]),10,8,3)['capacity_shortfall_bytes']==1)
check(m.plan(report([]),11,8,3)['candidate_plan_fits'])
# All equal hashes still consume one original per path.
check(m.plan(report([10,10,10]),100,0,0)['additional_stored_bytes']==30)
check(m.plan(report([10,10,10]),100,0,0)['peak_used_bytes']==40)
p=m.plan(r,1000,0,0,upload_limit=20,batch_bytes=25)
check(len(p['blocked_files'])==1)
check(p['blocked_files'][0]['reasons']==['effective_upload_limit','batch_transfer_limit'])
check(not p['candidate_plan_fits'])
# A blocked file must never appear in a transfer group. Capacity continues to
# describe all candidates conservatively, including the ones needing review.
check(p['candidate_count']==3 and p['additional_stored_bytes']==60 and p['peak_used_bytes']==70)
check(p['batch_eligible_candidate_count']==2 and p['batch_eligible_candidate_bytes']==30 and p['blocked_candidate_bytes']==30)
check([x['transfer_bytes'] for x in p['batches']]==[20,10])
check({f['path'] for b in p['batches'] for f in b['files']}=={'mfg/manual-0.pdf','mfg/manual-2.pdf'})
q=m.plan(report([20,25,30]),1000,0,0,upload_limit=20,batch_bytes=25)
check(q['blocked_files'][0]['reasons']==['effective_upload_limit','batch_transfer_limit'])
check(q['blocked_files'][1]['reasons']==['effective_upload_limit'])
check(q['batches']==[{'files':[{'path':'mfg/manual-0.pdf','bytes':20}],'transfer_bytes':20}])
check(q['batch_eligible_candidate_count']==1 and q['batch_eligible_candidate_bytes']==20 and q['blocked_candidate_bytes']==55)
check(q['additional_stored_bytes']==75 and q['peak_used_bytes']==95 and not q['candidate_plan_fits'])
q=m.plan(report([30]),1000,0,0,upload_limit=20,batch_bytes=25)
check(q['batches']==[] and q['batch_eligible_candidate_count']==0 and q['blocked_candidate_bytes']==30 and not q['candidate_plan_fits'])
# Reader pages and text consume independent retained storage. The original
# model must not report the combined plan as fitting without exact budgets.
y=report([10,30,20]);q=m.plan(y,85,10,5)
check(q['candidate_plan_fits'] and q['reader_asset_plan']=={
 'coverage':'not_supplied','budgeted_candidates':0,'unbudgeted_candidates':3,
 'observed_budgeted_retained_bytes':None,'largest_budgeted_transfer_overlap_bytes':None,
 'combined_required_capacity_with_reserve':None,'combined_capacity_shortfall_bytes':None,
 'candidate_and_reader_plan_fits':None})
def reader_budget(row,retained,overlap):
 return {'path':row['path'],'sha256':row['sha256'],'retained_bytes':retained,'transfer_overlap_bytes':overlap}
y['reader_asset_budgets']=[reader_budget(y['files'][0],7,2)]
q=m.plan(y,300,10,5)
check(q['candidate_plan_fits'] and q['reader_asset_plan']=={
 'coverage':'partial','budgeted_candidates':1,'unbudgeted_candidates':2,
 'observed_budgeted_retained_bytes':7,'largest_budgeted_transfer_overlap_bytes':2,
 'combined_required_capacity_with_reserve':None,'combined_capacity_shortfall_bytes':None,
 'candidate_and_reader_plan_fits':None})
y['reader_asset_budgets']+=[reader_budget(y['files'][1],11,13),reader_budget(y['files'][2],5,4)]
before=copy.deepcopy(y);q=m.plan(y,85,10,5)
check(q['candidate_plan_fits'] and q['reader_asset_plan']=={
 'coverage':'complete','budgeted_candidates':3,'unbudgeted_candidates':0,
 'observed_budgeted_retained_bytes':23,'largest_budgeted_transfer_overlap_bytes':13,
 'combined_required_capacity_with_reserve':111,'combined_capacity_shortfall_bytes':26,
 'candidate_and_reader_plan_fits':False})
check(y==before and m.plan(y,111,10,5)['reader_asset_plan']['candidate_and_reader_plan_fits'])
check(not m.plan(y,110,10,5)['reader_asset_plan']['candidate_and_reader_plan_fits'])
check(not m.plan(y,111,10,5,upload_limit=20)['reader_asset_plan']['candidate_and_reader_plan_fits'])
z=copy.deepcopy(y);z['complete']=False;z['errors']=[{'reason':'read_budget'}]
check(not m.plan(z,111,10,5)['reader_asset_plan']['candidate_and_reader_plan_fits'])
# If original upload's peak is higher, the combined planning value cannot
# lower it; multiple identical digests still count independent reader sets.
z=report([40]);z['reader_asset_budgets']=[reader_budget(z['files'][0],1,0)]
check(m.plan(z,80,0,0)['reader_asset_plan']['combined_required_capacity_with_reserve']==80)
z=report([]);z['reader_asset_budgets']=[]
check(m.plan(z,5,1,4)['reader_asset_plan']['candidate_and_reader_plan_fits'])
for bad in [None,{},[None], [dict(y['reader_asset_budgets'][0],path='unknown.pdf')],
 [dict(y['reader_asset_budgets'][0],sha256='b'*64)],
 [dict(y['reader_asset_budgets'][0],retained_bytes=True)],
 [dict(y['reader_asset_budgets'][0],retained_bytes=0)],
 [dict(y['reader_asset_budgets'][0],transfer_overlap_bytes=-1)],
 [dict(y['reader_asset_budgets'][0],transfer_overlap_bytes=1.5)],
 [dict(y['reader_asset_budgets'][0],extra=True)],
 [y['reader_asset_budgets'][0],y['reader_asset_budgets'][0]],
 [dict(y['reader_asset_budgets'][0],retained_bytes=m.MAX_VALUE),y['reader_asset_budgets'][1]]]:
 z=report([10,30,20]);z['reader_asset_budgets']=bad;reject(z)
# Exact bounds are eligible, and any candidate which breaks either independent
# limit is only listed in blocked_files, never a singleton over the batch cap.
q=m.plan(report([25,20]),1000,0,0,upload_limit=25,batch_bytes=25)
check(q['candidate_plan_fits'] and [x['transfer_bytes'] for x in q['batches']]==[25,20])
q=m.plan(report([26,20]),1000,0,0,upload_limit=30,batch_bytes=25)
check(q['blocked_files'][0]['reasons']==['batch_transfer_limit'] and [x['transfer_bytes'] for x in q['batches']]==[20])
# Known exclusions get a review-only inventory label, never a batch entry or
# verified image/archive/PDF claim. Owner excludes videos; only count them.
x=report([10]);x['files'] += [
 {'path':'mfg/oversized.pdf','status':'oversized','bytes':m.MAX_PDF+1},
 {'path':'mfg/scans/page-01.JPG','status':'non_pdf','bytes':50},
 {'path':'mfg/book.RAR','status':'non_pdf','bytes':20},
 {'path':'mfg/unknown.zip','status':'non_pdf'},
 {'path':'mfg/video.mp4','status':'video','bytes':999},
 {'path':'mfg/readme.txt','status':'non_pdf','bytes':8},
 {'path':'mfg/malicious.pdf','status':'symlink'}]
prior=copy.deepcopy(x);q=m.plan(x,1000,0,0)
check(q['review_required_files']==[
 {'path':'mfg/book.RAR','bytes_observed':20,'reason':'archive_review'},
 {'path':'mfg/oversized.pdf','bytes_observed':m.MAX_PDF+1,'reason':'oversized_pdf_review'},
 {'path':'mfg/scans/page-01.JPG','bytes_observed':50,'reason':'image_scan_review'},
 {'path':'mfg/unknown.zip','bytes_observed':None,'reason':'archive_review'}])
check(x==prior and q['candidate_plan_fits'] and q['candidate_count']==1 and q['excluded_record_count']==7)
check(q['excluded_counts']=={'oversized':1,'non_pdf':4,'video':1,'symlink':1})
check(q['batches']==[{'files':[{'path':'mfg/manual-0.pdf','bytes':10}],'transfer_bytes':10}] and q['additional_stored_bytes']==10)
for status,path,size in [('oversized','large.pdf',m.MAX_PDF),('non_pdf','page.jpg',True),('non_pdf','book.zip',-1)]:
 y=report([10]);y['files'].append({'path':path,'status':status,'bytes':size});reject(y)
# Exhaustively ensure eligible batches never exceed limits, preserve descending
# order, account for every candidate once, and leave conservative peak intact.
for sizes in itertools.product(range(1,5),repeat=3):
 for upload in range(1,5):
  for batch in range(1,5):
   y=report(sizes);q=m.plan(y,1000,0,0,upload_limit=upload,batch_bytes=batch)
   eligible=sorted((f for f in y['files'] if f['bytes']<=min(upload,batch)),key=lambda f:(-f['bytes'],f['path']))
   actual=[f for b in q['batches'] for f in b['files']]
   check(actual==[{'path':f['path'],'bytes':f['bytes']} for f in eligible] and all(b['transfer_bytes']==sum(f['bytes'] for f in b['files'])<=batch for b in q['batches']))
   check(q['batch_eligible_candidate_bytes']+q['blocked_candidate_bytes']==sum(sizes) and q['batch_eligible_candidate_count']+len(q['blocked_files'])==len(sizes))
   check(q['candidate_plan_fits']==(len(eligible)==len(sizes)) and q['peak_used_bytes']==m.plan(y,1000,0,0)['peak_used_bytes'])
for complete in [False]:
 x=report([10]);x['complete']=complete;x['errors']=[{'reason':'read_budget','path':'skipped.pdf'}]
 p=m.plan(x,1000,0,0);check(not p['candidate_plan_fits'] and p['additional_stored_bytes']==10)
x=report([10]);x['files'].append({'path':'video.mp4','status':'video','bytes':99999});check(m.plan(x,100,0,0)['excluded_record_count']==1)
for key,val in [('version',True),('version',2),('complete',1),('errors',None),('files',{}),('candidate_count',True),('candidate_count',0),('candidate_bytes',9)]:
 x=report([10]);x[key]=val;reject(x)
x=report([10]);x['errors']=[{'reason':'unreadable'}];reject(x)
for key,val in [('path','/tmp/a'),('path','../a'),('path','mfg//a'),('path','.'),('path','a\x00b'),('path','a'*4097),('status',None),('status','typo'),('status','read_budget'),('status','unreadable'),('status','changed'),('bytes',True),('bytes',0),('bytes',m.MAX_PDF+1),('bytes',1.5),('sha256','g'*64),('sha256','a'*63)]:
 x=report([10]);x['files'][0][key]=val;reject(x)
x=report([10,20]);x['files'][1]['path']=x['files'][0]['path'];reject(x)
for kwargs in [dict(upload_limit=0),dict(upload_limit=m.MAX_PDF+1),dict(batch_bytes=0)]:reject(report([10]),**kwargs)
for args in [(-1,0,0),(True,0,0),(1,-1,0),(1,0,-1),(m.MAX_VALUE+1,0,0)]:
 try:m.plan(report([10]),*args)
 except ValueError:check(True)
 else:raise AssertionError('bad limit accepted')
# Exhaustively compare advisory descending order against every sequential order.
for sizes in itertools.product(range(1,5),repeat=4):
 expected=min(max(sum(order[:i])+2*n for i,n in enumerate(order)) for order in set(itertools.permutations(sizes)))
 check(m.plan(report(sizes),1000,0,0)['peak_used_bytes']==expected)

def cli(data,*args):
 return subprocess.run([sys.executable,str(script),'--capacity-bytes','100','--used-bytes','0','--reserve-bytes','0',*args],input=data,capture_output=True)
a=cli(json.dumps(report([10])).encode());check(a.returncode==0 and json.loads(a.stdout)['candidate_plan_fits'])
a=cli(json.dumps(report([50,50])).encode());check(a.returncode==2 and json.loads(a.stdout)['capacity_shortfall_bytes']==50)
y=report([10]);y['reader_asset_budgets']=[]
a=cli(json.dumps(y).encode());check(a.returncode==2 and json.loads(a.stdout)['reader_asset_plan']['coverage']=='partial')
y['reader_asset_budgets']=[reader_budget(y['files'][0],75,15)]
a=cli(json.dumps(y).encode());check(a.returncode==0 and json.loads(a.stdout)['reader_asset_plan']['combined_required_capacity_with_reserve']==100)
y['reader_asset_budgets'][0]['transfer_overlap_bytes']=16
a=cli(json.dumps(y).encode());check(a.returncode==2 and json.loads(a.stdout)['reader_asset_plan']['combined_capacity_shortfall_bytes']==1)
for raw in [b'{"private-secret":',b'{"version":1,"version":2}',b'\xff',b'['*2000+b']'*2000,b' '* (m.MAX_INPUT+1)]:
 a=cli(raw);check(a.returncode==2 and json.loads(a.stdout)['error']=='invalid_inventory_or_limits' and b'private-secret' not in a.stdout)
print(f'{checks} capacity-planning checks passed')

# Archive review is advisory only and never reads member payload. Synthetic
# archives exercise actual central directory metadata and bounded error paths.
import tempfile
import zipfile
import struct
import stat
import warnings

with tempfile.TemporaryDirectory() as d:
    base=Path(d)
    def archive(entries, compression=zipfile.ZIP_STORED):
        p=base/'synthetic.zip'
        with warnings.catch_warnings():
            warnings.simplefilter('ignore',UserWarning)
            with zipfile.ZipFile(p,'w',compression=compression) as z:
                for name,data in entries:
                    z.writestr(name,data)
        return p

    def blocked(entries,reason,compression=zipfile.ZIP_STORED):
        p=archive(entries,compression)
        a=m.archive_review(str(p))
        check(a['status']=='blocked' and a['reason']==reason)
        check(a['advisory_only'] and not a['member_data_verified'] and not a['import_authorized'])

    p=archive([('folder/',b''),('folder/example.pdf',b'not PDF'),('folder/nested.zip',b'not ZIP')])
    saved=p.read_bytes()
    a=m.archive_review(str(p))
    check(a=={'version':1,'advisory_only':True,'status':'metadata_review_only','reason':None,
              'member_data_verified':False,'import_authorized':False,'entries':3,
              'declared_uncompressed_bytes':14,'declared_compressed_bytes':14,
              'pdf_extension_labels':1,'nested_archive_extension_labels':1})
    cli=subprocess.run([sys.executable,str(script),'--review-archive',str(p)],capture_output=True)
    check(cli.returncode==0 and json.loads(cli.stdout)==a and p.read_bytes()==saved)
    # Destroy payload without touching central records: result is intentionally
    # still metadata-only, not CRC/payload proof or a PDF validity assertion.
    raw=bytearray(saved); raw[raw.index(b'not PDF')]=0
    p.write_bytes(raw)
    check(m.archive_review(str(p))==a)
    for name in ['../outside.pdf','/absolute.pdf','C:/drive.pdf','a\\outside.pdf',
                 'a//empty.pdf','a/./dot.pdf','a/../up.pdf','a/trailing.','a/bad ',
                 'a/NUL.pdf','a/LPT9','a/secret\nline.pdf','a/'*33+'deep.pdf']:
        blocked([(name,b'x')],'unsafe_member_path')
    for entries in [[('x.pdf',b'x'),('x.pdf',b'y')],
                    [('X.pdf',b'x'),('x.pdf',b'y')],
                    [('caf\u00e9.pdf',b'x'),('cafe\u0301.pdf',b'y')],
                    [('a',b'x'),('a/b.pdf',b'y')],
                    [('a/b.pdf',b'x'),('a',b'y')],
                    [('a/',b''),('a',b'y')]]:
        blocked(entries,'duplicate_or_conflicting_path')
    symlink=zipfile.ZipInfo('link.pdf');symlink.create_system=3;symlink.external_attr=(stat.S_IFLNK|0o777)<<16
    blocked([(symlink,b'target')],'special_member_type')
    fifo=zipfile.ZipInfo('fifo.pdf');fifo.create_system=3;fifo.external_attr=(stat.S_IFIFO|0o600)<<16
    blocked([(fifo,b'x')],'special_member_type')
    blocked([('dir/',b'x')],'invalid_directory_size')
    blocked([('huge.pdf',b'0'*100000)],'member_resource_limit',zipfile.ZIP_DEFLATED)
    # Mutate central records only, keeping archive lengths fixed.
    def mutate(change, expected_status, expected_reason):
        p=archive([('ordinary.pdf',b'bytes')])
        raw=bytearray(p.read_bytes()); cd=raw.index(b'PK\x01\x02'); eocd=raw.rindex(b'PK\x05\x06')
        change(raw,cd,eocd)
        p.write_bytes(raw)
        a=m.archive_review(str(p))
        check((a['status'],a['reason'])==(expected_status,expected_reason))
        check('ordinary' not in json.dumps(a))
    mutate(lambda b,c,e:struct.pack_into('<H',b,c+8,1),'blocked','encrypted_member')
    mutate(lambda b,c,e:struct.pack_into('<H',b,c+10,99),'unsupported','compression_method')
    mutate(lambda b,c,e:struct.pack_into('<H',b,e+4,1),'unsupported','split_or_zip64')
    mutate(lambda b,c,e:struct.pack_into('<H',b,e+8,0),'unsupported','split_or_zip64')
    mutate(lambda b,c,e:(struct.pack_into('<H',b,e+8,10001),struct.pack_into('<H',b,e+10,10001)),'blocked','central_metadata_limit')
    mutate(lambda b,c,e:(struct.pack_into('<H',b,e+8,0),struct.pack_into('<H',b,e+10,0)),'blocked','entry_count_mismatch')
    mutate(lambda b,c,e:struct.pack_into('<L',b,c+42,e),'blocked','invalid_member_bounds')
    mutate(lambda b,c,e:struct.pack_into('<L',b,c+24,m.MAX_ZIP_MEMBER+1),'blocked','member_resource_limit')
    mutate(lambda b,c,e:struct.pack_into('<L',b,e+12,m.MAX_ZIP_CENTRAL+1),'blocked','central_metadata_limit')
    p=archive([])
    check(m.archive_review(str(p))['status']=='metadata_review_only')
    p.write_bytes(b'not an archive')
    check(m.archive_review(str(p))['status']=='blocked')
    check(m.archive_review(str(base/'not-even-present.rar'))['status']=='unsupported')
    check(m.archive_review(str(base/'not-even-present.7z'))['status']=='unsupported')
    p.unlink()
    p=archive([('ok.pdf',b'not PDF')])
    link=base/'linked.zip';link.symlink_to(p)
    check(m.archive_review(str(link))['status']=='blocked')
    folder=base/'folder.zip';folder.mkdir()
    check(m.archive_review(str(folder))['status']=='blocked')
    cli=subprocess.run([sys.executable,str(script),'--review-archive',str(base/'not-even-present.rar')],capture_output=True)
    check(cli.returncode==2 and json.loads(cli.stdout)['status']=='unsupported')
    # Exercise fixed aggregate boundary with tiny compressed declarations:
    # lower only the test policy ceiling, never the production configuration.
    old=m.MAX_ZIP_TOTAL;m.MAX_ZIP_TOTAL=9
    try:blocked([('one.pdf',b'12345'),('two.pdf',b'67890')],'aggregate_resource_limit')
    finally:m.MAX_ZIP_TOTAL=old
print(f'{checks} capacity and advisory archive metadata checks passed')
