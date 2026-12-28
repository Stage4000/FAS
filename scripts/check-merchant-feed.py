#!/usr/bin/env python3
"""Check a local Merchant RSS feed without changing it or contacting Google."""
import argparse
from collections import Counter
from decimal import Decimal
from html.parser import HTMLParser
import json
import re
from pathlib import Path
from urllib.parse import urlsplit
import sys
import xml.etree.ElementTree as ET

GOOGLE = '{http://base.google.com/ns/1.0}'


def inspect_feed(content):
    """Return actionable source issues, not Merchant Center approval status."""
    try:
        root = ET.fromstring(content)
    except ET.ParseError as error:
        raise ValueError('Feed is not valid XML: ' + str(error)) from error
    channel = root.find('channel')
    if root.tag != 'rss' or channel is None:
        raise ValueError('Expected an RSS Merchant feed with a channel element.')

    rows = []
    for index, element in enumerate(channel.findall('item'), start=1):
        rows.append({
            'item_number': index,
            'id': (element.findtext(GOOGLE + 'id') or '').strip(),
            'title': (element.findtext('title') or '').strip(),
            'link': (element.findtext('link') or '').strip(),
            'mpn': (element.findtext(GOOGLE + 'mpn') or '').strip(),
            'description': (element.findtext('description') or '').strip(),
        })

    counts = Counter(row['id'] for row in rows if row['id'])
    issues = []
    for row in rows:
        reference = {key: row[key] for key in ('item_number', 'id', 'title', 'link')}

        def add(code, message, severity='error', **details):
            issues.append(dict(reference, code=code, severity=severity, message=message, **details))

        if not row['id']:
            add('missing_id', 'Each product needs a stable, unique feed ID.')
        elif len(row['id']) > 50:
            add('id_too_long', 'Feed IDs must not exceed 50 characters.', characters=len(row['id']))
        if row['id'] and counts[row['id']] > 1:
            add('duplicate_id', 'Different items share an ID. Review the existing Merchant item before changing IDs.', occurrences=counts[row['id']])
        if len(row['mpn']) > 70:
            add('mpn_too_long', 'MPN exceeds 70 characters. Verify the complete part number; do not truncate or choose one from a list.', characters=len(row['mpn']))
        if 'ebay shipping calculator' in row['description'].lower():
            add('marketplace_shipping_copy', 'Review marketplace shipping wording before using it on the direct storefront.', severity='warning')

    return {
        'item_count': len(rows),
        'unique_id_count': len(counts),
        'error_count': sum(issue['severity'] == 'error' for issue in issues),
        'warning_count': sum(issue['severity'] == 'warning' for issue in issues),
        'merchant_center_status': 'not_checked',
        'issues': issues,
    }


# Optional snapshot parity is intentionally separate from feed lint. No fetches,
# ID reconstruction, browser execution, product writes or provider state.
SNAPSHOT_MAX = 4 * 1024 * 1024
SNAPSHOT_COUNT_MAX = 5000
AVAILABILITY = {'in_stock':'InStock','out_of_stock':'OutOfStock','preorder':'PreOrder','backorder':'BackOrder'}
CONDITION = {'new':'NewCondition','used':'UsedCondition','refurbished':'RefurbishedCondition'}
PAGE_CONDITION = dict(CONDITION,damaged='DamagedCondition')


def strict_json(raw):
    def unique(pairs):
        result = {}
        for key,value in pairs:
            if key in result:
                raise ValueError('Repeated JSON key.')
            result[key]=value
        return result
    def constant(_):
        raise ValueError('Non-finite JSON number.')
    return json.loads(raw,object_pairs_hook=unique,parse_float=Decimal,parse_constant=constant)


def https_url(value,canonical=False):
    if not isinstance(value,str) or not value or len(value)>4096 or any(c.isspace() for c in value):
        return False
    try:
        url=urlsplit(value)
        if url.port is not None and not 1<=url.port<=65535:return False
        return (url.scheme=='https' and bool(url.hostname) and not url.username and not url.password and
                not url.fragment and (not canonical or not url.query))
    except ValueError:
        return False


def decimal_amount(value):
    if isinstance(value,bool) or not isinstance(value,(str,int,Decimal)):
        return None
    raw=str(value)
    if not re.fullmatch(r'[0-9]{1,12}(?:\.[0-9]{1,2})?',raw):
        return None
    amount=Decimal(raw)
    return amount if amount>0 else None


def feed_price(value):
    parts=value.split(' ')
    return (decimal_amount(parts[0]),parts[1]) if len(parts)==2 and re.fullmatch(r'[A-Z]{3}',parts[1]) else (None,None)


def type_is(node,wanted):
    kind=node.get('@type') if isinstance(node,dict) else None
    return kind==wanted or kind=='https://schema.org/'+wanted


def schema_value(value,allowed):
    if not isinstance(value,str):
        return None
    for token in allowed.values():
        if value in ('https://schema.org/'+token,'http://schema.org/'+token):
            return token
    return None


class PageEvidence(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.canonicals=[];self.hero_links=[];self.og_images=[];self.scripts=[];self.current=None
    def handle_starttag(self,tag,attrs):
        a=dict(attrs)
        if tag in ('link','script','meta','a') and len(a)!=len(attrs):raise ValueError('Ambiguous structured attribute.')
        if tag=='link' and 'canonical' in (a.get('rel') or '').lower().split():
            self.canonicals.append(a.get('href'))
        if tag=='a' and a.get('id')=='product-image-original':self.hero_links.append(a.get('href'))
        if tag=='meta' and (a.get('property') or '').lower()=='og:image':self.og_images.append(a.get('content'))
        if tag=='script' and (a.get('type') or '').lower()=='application/ld+json':
            if self.current is not None:raise ValueError('Ambiguous structured data.')
            self.current=[]
    def handle_data(self,data):
        if self.current is not None:self.current.append(data)
    def handle_endtag(self,tag):
        if tag=='script' and self.current is not None:
            self.scripts.append(''.join(self.current));self.current=None
    def products(self):
        if self.current is not None:raise ValueError('Incomplete structured data.')
        nodes=[]
        for source in self.scripts:
            obj=strict_json(source)
            sequence=obj if isinstance(obj,list) else [obj]
            for node in sequence:
                if isinstance(node,dict) and isinstance(node.get('@graph'),list):
                    nodes.extend(node['@graph'])
                else:nodes.append(node)
        return [node for node in nodes if type_is(node,'Product')]


def load_snapshot_manifest(path):
    if path.stat().st_size>SNAPSHOT_MAX:raise ValueError('Snapshot manifest exceeds size limit.')
    with path.open('rb') as handle:raw=handle.read(SNAPSHOT_MAX+1)
    if len(raw)>SNAPSHOT_MAX:raise ValueError('Snapshot manifest exceeds size limit.')
    document=strict_json(raw)
    if not isinstance(document,dict) or set(document)!={'version','snapshots'} or type(document['version']) is not int or document['version']!=1 or not isinstance(document['snapshots'],list) or len(document['snapshots'])>SNAPSHOT_COUNT_MAX:
        raise ValueError('Invalid page snapshot manifest.')
    for row in document['snapshots']:
        if not isinstance(row,dict) or set(row)!={'id','url','status','html_file'} or not isinstance(row['id'],str) or not row['id'] or len(row['id'])>50 or not https_url(row['url'],True) or type(row['status']) is not int or not 100<=row['status']<=599:
            raise ValueError('Invalid page snapshot identity or status.')
        name=row['html_file']
        if row['status']==200:
            if not isinstance(name,str) or not name or len(name)>240 or Path(name).is_absolute() or any(x in ('','.','..') for x in name.split('/')) or '\\' in name or Path(name).suffix.lower() not in ('.html','.htm'):
                raise ValueError('Invalid local snapshot path.')
        elif name is not None:
            raise ValueError('Non-200 snapshots must have no HTML file.')
    return document['snapshots']


def read_snapshot(root,name):
    # Restrict all local reads to the explicit sibling snapshot bundle; no symlinks.
    root=root.resolve();path=root/name
    if any(p.is_symlink() for p in [path,*path.parents] if p!=root and root in p.parents):
        raise ValueError('Linked snapshot not accepted.')
    if not path.resolve().is_relative_to(root) or not path.is_file() or path.stat().st_size>SNAPSHOT_MAX:
        raise ValueError('Snapshot unavailable.')
    with path.open('rb') as handle:raw=handle.read(SNAPSHOT_MAX+1)
    if len(raw)>SNAPSHOT_MAX:raise ValueError('Snapshot exceeds size limit.')
    page=PageEvidence();page.feed(raw.decode('utf-8','strict'));page.close()
    return page


def inspect_page_parity(content,snapshots,snapshot_root):
    # Caller supplies locally saved manifest evidence; never infer page identity from SKU, title or row order.
    channel=ET.fromstring(content).find('channel')
    items=channel.findall('item')
    if len(items)>SNAPSHOT_COUNT_MAX:raise ValueError('Feed exceeds snapshot parity item limit.')
    def field(item,name):
        values=item.findall(GOOGLE+name)
        return (values[0].text or '').strip() if len(values)==1 and not len(values[0]) else ''
    def link(item):
        values=item.findall('link')
        return (values[0].text or '').strip() if len(values)==1 and not len(values[0]) else ''
    ids=Counter(field(item,'id') for item in items);links=Counter(link(item) for item in items)
    by_id={};snapshot_ids=Counter(row['id'] for row in snapshots);snapshot_links=Counter(row['url'] for row in snapshots)
    for row in snapshots:by_id[row['id']]=row
    outcomes=[]
    for index,item in enumerate(items,1):
        identity=field(item,'id');canonical=link(item)
        result={'item_number':index,'id':identity,'status':'not_checked','reason':None,'fields':{}}
        outcomes.append(result)
        if len(item.findall(GOOGLE+'id'))>1 or len(item.findall('link'))>1:result.update(status='ambiguous',reason='repeated_feed_identity_field');continue
        if not identity or len(identity)>50 or not https_url(canonical,True):result['reason']='invalid_feed_identity';continue
        if ids[identity]!=1 or links[canonical]!=1:result.update(status='ambiguous',reason='non_unique_feed_identity');continue
        snapshot=by_id.get(identity)
        if snapshot is None:result['reason']='snapshot_missing';continue
        if snapshot_ids[identity]!=1 or snapshot_links[snapshot['url']]!=1:result.update(status='ambiguous',reason='non_unique_snapshot_identity');continue
        if snapshot['url']!=canonical:result.update(status='ambiguous',reason='snapshot_link_differs');continue
        if snapshot['status']!=200:result['reason']='page_http_'+str(snapshot['status']);continue
        try:page=read_snapshot(snapshot_root,snapshot['html_file']);products=page.products()
        except (OSError,ValueError,UnicodeError,RecursionError):result['reason']='snapshot_unavailable_or_invalid';continue
        if page.canonicals!=[canonical] or len(products)!=1:
            result.update(status='ambiguous',reason='canonical_or_product_identity_unverified');continue
        product=products[0];offer=product.get('offers')
        if not type_is(offer,'Offer') or offer.get('url')!=canonical:
            result['reason']='single_exact_offer_unverified';continue
        regular,currency=feed_price(field(item,'price'))
        sale_raw=field(item,'sale_price');sale,sale_currency=feed_price(sale_raw)
        amount=regular
        if item.findall(GOOGLE+'sale_price'):
            if regular is None or sale is None or sale_currency!=currency or sale>=regular:amount=None;currency=None
            else:amount=sale
        page_amount=decimal_amount(offer.get('price'));page_currency=offer.get('priceCurrency')
        if not isinstance(page_currency,str) or not re.fullmatch(r'[A-Z]{3}',page_currency):page_currency=None
        # Full-size displayed lead is the authoritative FAS page selection, not
        # gallery array order or a resized thumbnail. Require corroboration by
        # the public OG and Product photo evidence; placeholder-only pages and
        # internally conflicting metadata remain not checked.
        image=product.get('image');schema_images=image if isinstance(image,list) else [image] if isinstance(image,str) else []
        page_image=None
        if len(page.hero_links)==1 and len(page.og_images)==1:
            hero=page.hero_links[0];parts=urlsplit(canonical)
            if isinstance(hero,str) and hero.startswith('/') and not hero.startswith('//'):
                hero=parts.scheme+'://'+parts.netloc+hero
            if https_url(hero) and page.og_images[0]==hero and hero in schema_images:
                page_image=hero
        expected_image=field(item,'image_link')
        pairs={'effective_price':(amount,page_amount),'currency':(currency,page_currency),
            'availability':(AVAILABILITY.get(field(item,'availability')),schema_value(offer.get('availability'),AVAILABILITY)),
            'condition':(CONDITION.get(field(item,'condition')),schema_value(offer.get('itemCondition'),PAGE_CONDITION)),
            'lead_image':(expected_image if https_url(expected_image) else None,page_image if https_url(page_image) else None)}
        # Do not include HTML, evidence paths, titles, customer data or raw image URLs in the parity report.
        for key,(expected,actual) in pairs.items():
            result['fields'][key]='not_checked' if expected is None or actual is None else 'match' if expected==actual else 'mismatch'
        if 'mismatch' in result['fields'].values():result.update(status='mismatch',reason='verified_field_difference')
        elif 'not_checked' in result['fields'].values():result['reason']='field_evidence_missing_or_invalid'
        else:result.update(status='match',reason='all_five_fields_verified')
    counts=Counter(row['status'] for row in outcomes)
    unmatched=sum(row['id'] not in ids for row in snapshots)
    return {'status':'complete' if items and counts['match']+counts['mismatch']==len(items) and not unmatched and all('not_checked' not in row['fields'].values() for row in outcomes) else 'incomplete',
            'matched':counts['match'],'mismatched':counts['mismatch'],'not_checked':counts['not_checked'],'ambiguous':counts['ambiguous'],
            'unmatched_snapshot_count':unmatched,'merchant_center_status':'not_checked','items':outcomes}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('feed', type=Path, help='Local RSS XML file. No network requests are made.')
    parser.add_argument('--page-snapshots',type=Path,help='Optional local JSON manifest of explicit canonical product page snapshots.')
    args = parser.parse_args()
    try:
        content=args.feed.read_bytes()
        report = inspect_feed(content)
        if args.page_snapshots is not None:
            rows=load_snapshot_manifest(args.page_snapshots)
            report['page_parity']=inspect_page_parity(content,rows,args.page_snapshots.parent)
    except (OSError, ValueError) as error:
        print(str(error), file=sys.stderr)
        return 2
    except RecursionError:
        print('Snapshot evidence exceeds structural limits.',file=sys.stderr)
        return 2
    print(json.dumps(report, indent=2, ensure_ascii=False))
    parity=report.get('page_parity')
    if report['error_count'] or (parity and parity['mismatched']):return 1
    if parity and parity['status']=='incomplete':return 3
    return 0


if __name__ == '__main__':
    sys.exit(main())
