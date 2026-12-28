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


# The public FAS product template uses one overview section and a simple
# primary price span. This is server-rendered text evidence, not computed style.
HTML_VOID={'area','base','br','col','embed','hr','img','input','link','meta','param','source','track','wbr'}
PRIMARY_NUMERIC={'product-price','display-4','fw-bold','text-danger'}
PRIMARY_UNAVAILABLE={'product-price','h2','fw-bold'}


def primary_amount(text):
    if not isinstance(text,str) or not re.fullmatch(r'\$(?:0|[1-9][0-9]{0,2}(?:,[0-9]{3}){0,3})\.[0-9]{2}',text):
        return None
    return decimal_amount(text[1:].replace(',',''))


def hidden_markup(tag,attrs,classes):
    # Only explicit semantic hiding or strike markup, presentational
    # classes and common inline declarations; no claim about resolved CSS.
    return (tag in ('script','style','template','noscript','s','del','strike') or 'hidden' in attrs or
            (attrs.get('aria-hidden') or '').lower()=='true' or
            bool({'visually-hidden','sr-only','invisible','text-decoration-line-through','line-through'} & classes) or
            any(re.fullmatch(r'd(?:-[a-z]+)?-none',x) for x in classes) or
            bool(re.search(r'(?:display\s*:\s*none|visibility\s*:\s*hidden|content-visibility\s*:\s*hidden|text-decoration(?:-line)?\s*:\s*[^;]*\bline-through\b)',attrs.get('style') or '',re.I)))


class PageEvidence(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.canonicals=[];self.hero_links=[];self.og_images=[];self.scripts=[];self.current=None
        self.primary_chain=[];self.primary_overviews=0;self.primary_valid_overviews=0;self.primary_prices=[];self.primary_capture=None
    def handle_starttag(self,tag,attrs):
        a=dict(attrs)
        classes=set((a.get('class') or '').split())
        explicit_hidden=hidden_markup(tag,a,classes)
        parent_blocked=self.primary_chain[-1][1] if self.primary_chain else False
        parent_overview=self.primary_chain[-1][2] if self.primary_chain else False
        # Duplicate ancestor attributes have ambiguous source meaning (HTML
        # normally favors the first, whereas dict() retains the last).
        # Refuse primary evidence under such ancestry without changing
        # separately collected canonical, image or structured Offer fields.
        blocked=explicit_hidden or parent_blocked or len(a)!=len(attrs)
        if self.primary_capture is not None:
            # Primary source uses plain text only; nested markup is not a
            # substitute for the authoritative span.
            self.primary_capture['valid']=False
        is_overview='product-overview' in classes
        if is_overview:self.primary_overviews+=1
        exact_overview=(tag=='section' and classes=={'product-overview'} and
                        len(a)==len(attrs) and set(a)=={'class','aria-label'} and
                        a.get('aria-label')=='Product overview' and not blocked)
        if exact_overview:self.primary_valid_overviews+=1
        if 'product-price' in classes and parent_overview:
            self.primary_prices.append(None)
            if self.primary_capture is None:
                # Require exactly the current plain FAS span in the exact
                # overview. Related/crossed-out prices cannot stand in for it.
                valid=(tag=='span' and classes in (PRIMARY_NUMERIC,PRIMARY_UNAVAILABLE)
                       and set(a)=={'class'} and len(a)==len(attrs) and not blocked)
                if valid:
                    self.primary_capture={'index':len(self.primary_prices)-1,'tag':tag,
                                          'classes':classes,'valid':True,'text':[]}
        if tag not in HTML_VOID:
            if len(self.primary_chain)>=256:raise ValueError('HTML nesting exceeds evidence boundary.')
            self.primary_chain.append((tag,blocked,exact_overview or parent_overview))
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
        if self.primary_capture is not None:self.primary_capture['text'].append(data)
    def handle_comment(self,data):
        if self.primary_capture is not None:self.primary_capture['valid']=False
    def handle_endtag(self,tag):
        if self.primary_capture is not None:
            capture=self.primary_capture
            if tag==capture['tag']:
                if capture['valid']:
                    text=''.join(capture['text']).strip()
                    self.primary_prices[capture['index']]=(capture['classes'],text)
                self.primary_capture=None
            else:capture['valid']=False
        # End tags may implicitly close earlier HTML elements. Only ancestry
        # explicitly present in the source is accepted, never DOM reconstruction.
        for index in range(len(self.primary_chain)-1,-1,-1):
            if self.primary_chain[index][0]==tag:
                del self.primary_chain[index:]
                break
        if tag=='script' and self.current is not None:
            self.scripts.append(''.join(self.current));self.current=None
    def primary_price(self):
        if self.primary_overviews>1 or len(self.primary_prices)>1:
            return None,'ambiguous'
        if self.primary_overviews==0:return None,'missing'
        if self.primary_valid_overviews!=1 or any(frame[2] for frame in self.primary_chain):
            return None,'invalid'
        if not self.primary_prices:return None,'missing'
        candidate=self.primary_prices[0]
        if candidate is None or self.primary_capture is not None:
            return None,'invalid'
        classes,text=candidate
        if classes==PRIMARY_UNAVAILABLE and text=='Price unavailable':
            return None,'unavailable'
        amount=primary_amount(text) if classes==PRIMARY_NUMERIC else None
        return (amount,'verified') if amount is not None else (None,'invalid')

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
        primary,primary_state=page.primary_price()
        # The current storefront dollar text is comparable to the known USD
        # offer only. The separate existing structured currency field stays.
        if primary_state=='verified' and currency!='USD':
            primary=None;primary_state='currency_not_comparable'
        result['primary_price_evidence']=primary_state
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
            'lead_image':(expected_image if https_url(expected_image) else None,page_image if https_url(page_image) else None),
            'primary_price_text':(amount,primary)}
        # Do not include HTML, evidence paths, titles, customer data or raw image URLs in the parity report.
        for key,(expected,actual) in pairs.items():
            result['fields'][key]='not_checked' if expected is None or actual is None else 'match' if expected==actual else 'mismatch'
        if 'mismatch' in result['fields'].values():result.update(status='mismatch',reason='verified_field_difference')
        elif 'not_checked' in result['fields'].values():result['reason']='field_evidence_missing_or_invalid'
        else:result.update(status='match',reason='all_six_fields_verified')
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
