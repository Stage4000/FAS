"""Public source native-select inventory, not a production crawl or proof of CSS rendering."""
from pathlib import Path
import re
ROOT=Path(__file__).resolve().parents[1]
expected={
 'products.php':['manufacturerFilter','modelFilter'],
 'api/products.php':['manufacturerFilter','modelFilter'],
 'product.php':['product-estimate-state'],
 'includes/product-translation.php':['product-translation-language'],
 'cart.php':['cart-estimate-state'],
 'checkout.php':['checkout-state'],
}
files=set(ROOT.glob('*.php'))
for name in ('includes','api','manuals','src/showcase'):
 files.update((ROOT/name).rglob('*.php'))
found={}
for file in sorted(files):
 text=file.read_text();relative=str(file.relative_to(ROOT))
 # Inspect source literals only, preserving PHP expressions embedded in attributes.
 starts=list(re.finditer(r'<select\b',text,re.I));ids=[]
 for start in starts:
  opening=text[start.start():start.start()+500]
  match=re.match(r'<select\b[^>]*?\bid\s*=\s*[\'\"]([^\'\"]+)[\'\"]',opening,re.I)
  assert match, 'Unreviewed native select missing exact source identity: '+relative
  ids.append(match.group(1))
 if ids:found[relative]=ids
 assert not re.search(r'\brole\s*=\s*[\'\"](?:combobox|listbox|menu)[\'\"]|\bdata-bs-toggle\s*=\s*[\'\"]dropdown[\'\"]',text,re.I), 'Unreviewed custom dropdown: '+relative
assert found==expected,(found,expected)
for script in (ROOT/'public/js').rglob('*'):
 if script.suffix not in ('.js','.mjs') or script.name.endswith('.min.js'):continue
 code=script.read_text()
 assert not re.search(r'createElement\s*\(\s*[\'\"]select[\'\"]|<select\b|role\s*=\s*[\'\"](?:combobox|listbox|menu)[\'\"]',code,re.I), 'Review JS-rendered dropdown: '+str(script.relative_to(ROOT))
print(f'PASS all six distinct customer native selects across full/AJAX catalog, product, cart and checkout; no separate custom select literal in {len(files)} public PHP paths or first-party JS.')
