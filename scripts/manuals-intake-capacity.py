#!/usr/bin/env python3
"""Read-only arithmetic planning from a bounded inventory JSON, never an importer."""
import argparse
import io
import json
import os
import stat
import struct
import unicodedata
import zipfile
from pathlib import PurePosixPath
import re
import sys

MAX_INPUT = 32 * 1024 * 1024
MAX_RECORDS = 100000
MAX_VALUE = 2**53 - 1
MAX_PDF = 50 * 1024 * 1024
IMAGE_REVIEW = {'.jpg', '.jpeg', '.png', '.tif', '.tiff'}
ARCHIVE_REVIEW = {'.zip', '.rar', '.7z', '.tar', '.gz'}


# Independent, bounded advisory review of an explicitly provided local ZIP.
# It never follows paths from an inventory or opens/decompresses members.
MAX_ZIP_BYTES = 512 * 1024 * 1024
MAX_ZIP_CENTRAL = 8 * 1024 * 1024
MAX_ZIP_ENTRIES = 10000
MAX_ZIP_MEMBER = MAX_PDF
MAX_ZIP_TOTAL = 1024 * 1024 * 1024
MAX_ZIP_RATIO = 100


def archive_review(path):
    def result(status, reason=None, **counts):
        return {'version':1,'advisory_only':True,'status':status,
                'reason':reason,'member_data_verified':False,
                'import_authorized':False,**counts}

    suffix=PurePosixPath(path).suffix.lower()
    if suffix!='.zip':
        return result('unsupported','zip_only')
    try:
        # No fallback on platforms lacking no-follow support. Opening a FIFO
        # must not block before its type can be rejected.
        if not hasattr(os,'O_NOFOLLOW') or not hasattr(os,'O_NONBLOCK'):
            return result('unsupported','read_only_open_unavailable')
        fd=os.open(path,os.O_RDONLY|os.O_NOFOLLOW|os.O_NONBLOCK)
        with os.fdopen(fd,'rb') as handle:
            before=os.fstat(handle.fileno())
            if not stat.S_ISREG(before.st_mode):
                return result('blocked','non_regular_file')
            size=before.st_size
            if size<22 or size>MAX_ZIP_BYTES:
                return result('blocked','archive_size_limit')
            # Read at most one standard EOCD + the maximum ZIP comment.
            tail_size=min(size,22+65535)
            handle.seek(size-tail_size)
            tail=handle.read(tail_size)
            offset=tail.rfind(b'PK\x05\x06')
            if offset<0 or len(tail)-offset<22:
                return result('blocked','invalid_end_record')
            _,disk,central_disk,disk_count,count,central_size,central_start,comment=struct.unpack_from('<4s4H2LH',tail,offset)
            if offset+22+comment!=len(tail):
                return result('blocked','invalid_end_record')
            if disk or central_disk or disk_count!=count or count==65535 or central_size==0xffffffff or central_start==0xffffffff:
                return result('unsupported','split_or_zip64')
            if count>MAX_ZIP_ENTRIES or central_size>MAX_ZIP_CENTRAL:
                return result('blocked','central_metadata_limit')
            if central_start+central_size!=size-tail_size+offset or central_size<count*46:
                return result('blocked','invalid_central_bounds')

            # Count bounded central records before the library creates any
            # ZipInfo objects. Do not trust a maliciously small EOCD count.
            handle.seek(central_start)
            central=handle.read(central_size)
            if len(central)!=central_size:
                return result('blocked','invalid_central_bounds')
            cursor=0
            for _ in range(count):
                if cursor+46>len(central) or central[cursor:cursor+4]!=b'PK\x01\x02':
                    return result('blocked','entry_count_mismatch')
                lengths=struct.unpack_from('<3H',central,cursor+28)
                cursor+=46+sum(lengths)
            if cursor!=central_size:
                return result('blocked','entry_count_mismatch')
            # Parse only the captured bounded metadata. Construct a minimal
            # in-memory central directory with a normalized end record; do
            # not let the library re-read concurrently changed input or seek
            # into actual member data. Central header offsets stay original.
            metadata=io.BytesIO(central+struct.pack('<4s4H2LH',b'PK\x05\x06',
                0,0,count,count,central_size,0,0))
            del central
            with zipfile.ZipFile(metadata,'r') as archive:
                entries=archive.infolist()
                if len(entries)!=count:
                    return result('blocked','entry_count_mismatch')
                seen={}; ancestors=set(); offsets=set()
                total=0; compressed=0; pdf_labels=0; nested_labels=0
                for entry in entries:
                    raw=entry.orig_filename
                    directory=raw.endswith('/')
                    name=raw[:-1] if directory else raw
                    parts=name.split('/')
                    if not name or len(raw)>1024 or len(parts)>32 or any(
                        not part or part in ('.','..') or part.endswith(('.', ' ')) or
                        ':' in part or chr(92) in part or
                        any(unicodedata.category(ch).startswith('C') for ch in part)
                        or part.split('.')[0].upper() in {'CON','PRN','AUX','NUL',
                            *('COM'+str(i) for i in range(1,10)),
                            *('LPT'+str(i) for i in range(1,10))}
                        for part in parts):
                        return result('blocked','unsafe_member_path')
                    key=tuple(unicodedata.normalize('NFC',part).casefold() for part in parts)
                    if key in seen or any(seen.get(key[:i]) is False for i in range(1,len(key))) or (not directory and key in ancestors):
                        return result('blocked','duplicate_or_conflicting_path')
                    seen[key]=directory
                    ancestors.update(key[:i] for i in range(1,len(key)))
                    mode=stat.S_IFMT(entry.external_attr>>16)
                    if mode not in (0,stat.S_IFDIR if directory else stat.S_IFREG) or entry.external_attr & 0x400:
                        return result('blocked','special_member_type')
                    if entry.flag_bits & 0x2041:
                        return result('blocked','encrypted_member')
                    if entry.extract_version>=45 or entry.volume:
                        return result('unsupported','split_or_zip64')
                    if entry.compress_type not in (zipfile.ZIP_STORED,zipfile.ZIP_DEFLATED):
                        return result('unsupported','compression_method')
                    if entry.header_offset in offsets or not 0<=entry.header_offset<central_start or entry.header_offset+30+entry.compress_size>central_start:
                        return result('blocked','invalid_member_bounds')
                    offsets.add(entry.header_offset)
                    if directory and entry.file_size:
                        return result('blocked','invalid_directory_size')
                    if (entry.file_size>MAX_ZIP_MEMBER or
                        entry.file_size>MAX_ZIP_RATIO*max(1,entry.compress_size) or
                        entry.compress_type==zipfile.ZIP_STORED and entry.file_size!=entry.compress_size):
                        return result('blocked','member_resource_limit')
                    total+=entry.file_size
                    compressed+=entry.compress_size
                    if total>MAX_ZIP_TOTAL or compressed>central_start:
                        return result('blocked','aggregate_resource_limit')
                    if not directory:
                        suffix=PurePosixPath(name).suffix.lower()
                        pdf_labels+=suffix=='.pdf'
                        nested_labels+=suffix in ARCHIVE_REVIEW
                after=os.fstat(handle.fileno())
                if (before.st_size,before.st_mtime_ns,before.st_ctime_ns)!=(after.st_size,after.st_mtime_ns,after.st_ctime_ns):
                    return result('blocked','changed_during_review')
                return result('metadata_review_only',entries=count,
                    declared_uncompressed_bytes=total,declared_compressed_bytes=compressed,
                    pdf_extension_labels=pdf_labels,nested_archive_extension_labels=nested_labels)
    except (OSError,ValueError,UnicodeError,NotImplementedError,zipfile.BadZipFile,struct.error,OverflowError):
        # No raw paths, member names, archive comments or exceptions in output.
        return result('blocked','archive_unreadable_or_invalid')


def integer(value, name, minimum=0, maximum=MAX_VALUE):
    if type(value) is not int or not minimum <= value <= maximum:
        raise ValueError('Invalid ' + name)
    return value


def plan(report, capacity, used, reserve, upload_limit=MAX_PDF, batch_bytes=256*1024*1024):
    for value, name in [(capacity,'capacity'),(used,'used'),(reserve,'reserve')]:
        integer(value,name)
    integer(upload_limit,'upload_limit',1,MAX_PDF)
    integer(batch_bytes,'batch_bytes',1)
    if not isinstance(report,dict) or type(report.get('version')) is not int or report.get('version') != 1 or type(report.get('complete')) is not bool:
        raise ValueError('Invalid inventory envelope')
    errors=report.get('errors')
    if not isinstance(errors,list) or len(errors)>MAX_RECORDS or (report['complete'] and errors):
        raise ValueError('Inconsistent inventory completeness')
    records=report.get('files')
    if not isinstance(records,list) or len(records)>MAX_RECORDS:
        raise ValueError('Invalid inventory records')
    seen=set(); candidates=[]; candidate_digests={}; excluded=0; excluded_counts={}; review_required=[]
    for record in records:
        if not isinstance(record,dict): raise ValueError('Invalid inventory record')
        path=record.get('path'); status=record.get('status')
        if not isinstance(path,str) or not path or len(path)>4096 or path.startswith('/') or any(x in ('','.', '..') for x in path.split('/')) or '\x00' in path:
            raise ValueError('Invalid relative path label')
        if path in seen: raise ValueError('Duplicate path label')
        seen.add(path)
        if status not in ('candidate','video','non_pdf','empty','oversized','read_budget','changed','bad_header','unreadable','symlink','non_regular'):
            raise ValueError('Invalid record status')
        if report['complete'] and status in ('read_budget','changed','unreadable'):
            raise ValueError('Inconsistent inventory completeness')
        if status!='candidate':
            excluded+=1;excluded_counts[status]=excluded_counts.get(status,0)+1
            # Labels only: never open or identify these as valid documents.
            suffix=PurePosixPath(path).suffix.lower()
            reason=None
            if status=='oversized': reason='oversized_pdf_review'
            elif status=='non_pdf' and suffix in IMAGE_REVIEW: reason='image_scan_review'
            elif status=='non_pdf' and suffix in ARCHIVE_REVIEW: reason='archive_review'
            if reason:
                size=record.get('bytes')
                if size is not None:
                    size=integer(size,'review record bytes',MAX_PDF+1 if status=='oversized' else 0)
                review_required.append({'path':path,'bytes_observed':size,'reason':reason})
            continue
        size=integer(record.get('bytes'),'candidate bytes',1,MAX_PDF)
        digest=record.get('sha256')
        if not isinstance(digest,str) or re.fullmatch('[0-9a-f]{64}',digest) is None:
            raise ValueError('Invalid candidate digest')
        candidates.append({'path':path,'bytes':size})
        candidate_digests[path]=digest
    total=sum(x['bytes'] for x in candidates)
    if integer(report.get('candidate_count'),'candidate_count')!=len(candidates) or integer(report.get('candidate_bytes'),'candidate_bytes')!=total:
        raise ValueError('Inconsistent candidate totals')
    # Public page assets are an additional stored set, not a ratio derived
    # from PDF size. Accept only explicitly budgeted bytes bound to the exact
    # candidate path and source digest; missing estimates remain unknown.
    asset_records=report.get('reader_asset_budgets')
    asset_bytes=0; asset_overlap=0; budgeted=set()
    if 'reader_asset_budgets' in report:
        if not isinstance(asset_records,list) or len(asset_records)>len(candidates):
            raise ValueError('Invalid reader asset budgets')
        for item in asset_records:
            if not isinstance(item,dict) or set(item)!={'path','sha256','retained_bytes','transfer_overlap_bytes'}:
                raise ValueError('Invalid reader asset budget')
            path=item['path']
            digest=item['sha256']
            if not isinstance(path,str) or path not in candidate_digests or path in budgeted or digest!=candidate_digests[path]:
                raise ValueError('Reader asset budget identity mismatch')
            retained=integer(item['retained_bytes'],'reader retained bytes',1)
            overlap=integer(item['transfer_overlap_bytes'],'reader transfer overlap bytes')
            budgeted.add(path); asset_bytes+=retained;asset_overlap=max(asset_overlap,overlap)
        integer(asset_bytes,'total reader retained bytes')
    full_asset_budget=asset_records is not None and len(budgeted)==len(candidates)
    # The real importer currently stores each path separately, even exact duplicates.
    # Largest-first reduces temporary-copy peaks for sequential processing; it is
    # an advisory order only, not a concurrent upload scheduler or authorization.
    candidates.sort(key=lambda x:(-x['bytes'],x['path']))
    stored=0; peak=used; batches=[]; batch=[]; batch_total=0; blocked=[]
    eligible_count=0; eligible_bytes=0
    for item in candidates:
        # Keep the conservative all-candidate capacity estimate, even when a
        # file cannot enter the proposed transfer groups in this inventory.
        size=item['bytes'];peak=max(peak,used+stored+2*size);stored+=size
        reasons=[]
        if size>upload_limit: reasons.append('effective_upload_limit')
        if size>batch_bytes: reasons.append('batch_transfer_limit')
        if reasons:
            blocked.append({**item,'reasons':reasons})
            continue
        eligible_count+=1;eligible_bytes+=size
        if batch and batch_total+size>batch_bytes:
            batches.append({'files':batch,'transfer_bytes':batch_total});batch=[];batch_total=0
        batch.append(item);batch_total+=size
    if batch:batches.append({'files':batch,'transfer_bytes':batch_total})
    required=peak+reserve
    complete=report['complete']
    # Conservative serial same-budget host model: allow all originals and
    # reader sets to be retained while the largest additional transfer overlap
    # is present. Do not conflate this with off-host generation free space.
    combined_required=max(peak,used+total+asset_bytes+asset_overlap)+reserve if full_asset_budget else None
    combined_fits=(complete and not blocked and combined_required<=capacity) if full_asset_budget else None
    reader_plan={'coverage':'complete' if full_asset_budget else ('partial' if asset_records is not None else 'not_supplied'),
                 'budgeted_candidates':len(budgeted),'unbudgeted_candidates':len(candidates)-len(budgeted),
                 'observed_budgeted_retained_bytes':asset_bytes if asset_records is not None else None,
                 'largest_budgeted_transfer_overlap_bytes':asset_overlap if asset_records is not None else None,
                 'combined_required_capacity_with_reserve':combined_required,
                 'combined_capacity_shortfall_bytes':max(0,combined_required-capacity) if full_asset_budget else None,
                 'candidate_and_reader_plan_fits':combined_fits}
    return {'version':1,'estimates_only':True,'inventory_complete':complete,
            'capacity_bytes':capacity,'used_bytes':used,'reserve_bytes':reserve,
            'effective_upload_limit':upload_limit,'batch_transfer_limit':batch_bytes,
            'candidate_count':len(candidates),'excluded_record_count':excluded,'excluded_counts':excluded_counts,
            'additional_stored_bytes':total,'final_used_bytes':used+total,
            'peak_used_bytes':peak,'required_capacity_with_reserve':required,
            'capacity_shortfall_bytes':max(0,required-capacity),
            'candidate_plan_fits':complete and not blocked and required<=capacity,
            'blocked_files':blocked,'batches':batches,
            'batch_eligible_candidate_count':eligible_count,'batch_eligible_candidate_bytes':eligible_bytes,
            'blocked_candidate_bytes':total-eligible_bytes,
            'review_required_files':sorted(review_required,key=lambda r:r['path']),
            'reader_asset_plan':reader_plan,
            'limitations':['Arithmetic estimate only; inventory and capacity inputs are not authenticated or refreshed.',
                'One stored copy per candidate; duplicate hashes do not reduce storage.',
                'Serial processing assumes one extra full temporary upload copy on the same capacity budget; batches are review groups, not parallel uploads.',
                'Reserve must cover database, filesystem allocation, logs, other site growth, retries and concurrent work; no automatic reserve is inferred.',
                'candidate_plan_fits estimates stored originals only. Reader assets are additional: complete source-bound explicit budgets are required for a separate combined estimate. No PDF-size compression ratio is inferred.',
                'Reader estimate conservatively retains all original and generated sets while the largest explicitly supplied additional serial transfer overlap exists on the same host budget; off-host generation reserve and actual host usage/quota require separate verification.',
                'Batches include only individually eligible candidates, never blocked files. The capacity estimate still includes all candidates; eligibility is not authorization or a fitting-plan claim.',
                'Review-required oversized, image and archive labels are unverified metadata only, not PDF validation or conversion instructions. Excluded and unobserved files are not planned. Incomplete inventory cannot yield a fitting whole-library result.',
                'No files opened by record paths, fetched, imported, compressed, deleted or published. Rights, valid PDF and production acceptance remain required.']}


def unique_object(pairs):
    result={}
    for key,value in pairs:
        if key in result: raise ValueError('Duplicate JSON key')
        result[key]=value
    return result


def main():
    if len(sys.argv)>1 and sys.argv[1]=='--review-archive':
        parser=argparse.ArgumentParser(description='Advisory local ZIP central-directory metadata review; no extraction.')
        parser.add_argument('--review-archive',required=True,metavar='LOCAL_ZIP')
        args=parser.parse_args()
        report=archive_review(args.review_archive)
        print(json.dumps(report,ensure_ascii=True,sort_keys=True))
        return 0 if report['status']=='metadata_review_only' else 2
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--capacity-bytes',type=int,required=True)
    parser.add_argument('--used-bytes',type=int,required=True)
    parser.add_argument('--reserve-bytes',type=int,required=True)
    parser.add_argument('--upload-limit-bytes',type=int,default=MAX_PDF)
    parser.add_argument('--batch-bytes',type=int,default=256*1024*1024)
    args=parser.parse_args()
    try:
        raw=sys.stdin.buffer.read(MAX_INPUT+1)
        if len(raw)>MAX_INPUT: raise ValueError('Inventory input exceeds 32 MiB')
        result=plan(json.loads(raw,object_pairs_hook=unique_object),args.capacity_bytes,args.used_bytes,args.reserve_bytes,args.upload_limit_bytes,args.batch_bytes)
    except (ValueError,TypeError,RecursionError,UnicodeError) as error:
        # Do not echo untrusted source text or filenames in parse errors.
        print(json.dumps({'version':1,'error':'invalid_inventory_or_limits','estimates_only':True}));return 2
    print(json.dumps(result,ensure_ascii=True,sort_keys=True))
    reader=result['reader_asset_plan']
    # With no optional budgets this remains the original-only CLI contract.
    # An explicitly supplied incomplete or non-fitting combined plan cannot
    # masquerade as a successful requested reader storage plan.
    return 0 if result['candidate_plan_fits'] and (reader['coverage']=='not_supplied' or reader['candidate_and_reader_plan_fits'] is True) else 2


if __name__=='__main__':
    sys.exit(main())
