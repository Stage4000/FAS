/* Catalog URLs carry the same scope in ordinary navigation and AJAX requests. */
function fasCatalogParamsFromUrl(value) {
    const url = new URL(value, window.location.origin);
    const params = new URLSearchParams(url.search);
    const parts = url.pathname.split('/').filter(Boolean);
    const catalogParts = parts.map(part => part.toLowerCase());
    const categories = ['motorcycle', 'atv', 'boat', 'automotive', 'gifts', 'other'];
    const collections = ['trending', 'best-sellers', 'recent-arrivals', 'free-shipping', 'sale'];
    if (catalogParts[0] === 'products') {
        let index = 1;
        if (collections.includes(catalogParts[index])) {
            params.set('collection', catalogParts[index]);
        } else {
            if (categories.includes(catalogParts[index])) params.set('category', catalogParts[index++]);
            if (catalogParts[index] === 'make') {
                if (parts[index + 1]) params.set('manufacturer_slug', catalogParts[index + 1]);
                if (parts[index + 2]) params.set('model_slug', catalogParts[index + 2]);
            }
        }
    }
    ['category', 'collection', 'manufacturer_slug', 'model_slug'].forEach(key => {
        if (params.has(key)) params.set(key, params.get(key).toLowerCase());
    });
    return params;
}

function fasCatalogNavigationUrl(input) {
    const params = new URLSearchParams(input);
    ['category', 'collection', 'manufacturer_slug', 'model_slug'].forEach(key => {
        if (params.has(key)) params.set(key, params.get(key).toLowerCase());
    });
    let path = '/products';
    const aliases = {best:'best-sellers', recent:'recent-arrivals', free_shipping:'free-shipping'};
    if (params.get('collection')) {
        const collection = params.get('collection');
        path += '/' + encodeURIComponent(aliases[collection] || collection);
    } else {
        if (params.get('category')) path += '/' + encodeURIComponent(params.get('category'));
        if (params.get('manufacturer_slug')) {
            path += '/make/' + encodeURIComponent(params.get('manufacturer_slug'));
            if (params.get('model_slug')) path += '/' + encodeURIComponent(params.get('model_slug'));
        }
    }
    ['category', 'collection', 'manufacturer_slug', 'model_slug'].forEach(key => params.delete(key));
    return path + (params.toString() ? '?' + params.toString() : '');
}

let fasCatalogPageTitle = '';
let fasCatalogTitleObserver = null;
function fasSetCatalogTitle(title) {
    fasCatalogPageTitle = title;
    document.title = title;
    const titleElement = document.querySelector('title');
    if (!fasCatalogTitleObserver && titleElement && typeof MutationObserver !== 'undefined') {
        // Chat tab notifications can restore a title cached before AJAX navigation.
        // Keep this catalog's title aligned with its current results and metadata.
        fasCatalogTitleObserver = new MutationObserver(() => {
            if (document.title !== fasCatalogPageTitle) document.title = fasCatalogPageTitle;
        });
        fasCatalogTitleObserver.observe(titleElement, {childList: true, characterData: true, subtree: true});
    }
}
if (typeof document !== 'undefined') fasSetCatalogTitle(document.title);

function fasApplyCatalogMetadata(metadata) {
    if (!metadata) return;
    fasSetCatalogTitle(metadata.title);
    const values = [
        ['meta[name="description"]', 'content', metadata.description],
        ['meta[name="robots"]', 'content', metadata.robots],
        ['link[rel="canonical"]', 'href', metadata.canonical],
        ['meta[property="og:title"]', 'content', metadata.title],
        ['meta[property="og:description"]', 'content', metadata.description],
        ['meta[property="og:url"]', 'content', metadata.canonical],
        ['meta[name="twitter:title"]', 'content', metadata.title],
        ['meta[name="twitter:url"]', 'content', metadata.canonical],
        ['meta[name="twitter:description"]', 'content', metadata.description],
    ];
    values.forEach(([selector, attribute, value]) => {
        document.querySelector(selector)?.setAttribute(attribute, value);
    });
    document.querySelectorAll('script[type="application/ld+json"]').forEach(script => {
        try {
            if (['BreadcrumbList', 'CollectionPage', 'ItemList'].includes(JSON.parse(script.textContent)['@type'])) script.remove();
        } catch (_) { /* Preserve unrelated structured data. */ }
    });
    (metadata.schemas || []).forEach(schema => {
        const script = document.createElement('script');
        script.type = 'application/ld+json';
        script.textContent = JSON.stringify(schema);
        document.head.appendChild(script);
    });
}

/* Narrow a long native model list locally, without changing catalog query state. */
const fasModelFinderStates = new WeakMap();

function fasDetachModelFinder(select) {
    const state = fasModelFinderStates.get(select);
    if (!state) return;
    const selected = select.value;
    const fragment = document.createDocumentFragment();
    state.options.forEach(option => fragment.appendChild(option));
    select.replaceChildren(fragment);
    select.value = selected;
    state.wrapper.remove();
    fasModelFinderStates.delete(select);
}

function fasAttachModelFinder(select) {
    if (!select || select.disabled || fasModelFinderStates.has(select)) return;
    const options = Array.from(select.options);
    const choices = options.filter(option => option.value !== '');
    if (choices.length < 12) return;

    const wrapper = document.createElement('div');
    wrapper.className = 'mb-2';
    const label = document.createElement('label');
    label.className = 'form-label small fw-semibold mb-1';
    label.htmlFor = 'modelFilterFinder';
    label.textContent = 'Find a model or part number';
    const input = document.createElement('input');
    input.className = 'form-control form-control-sm';
    input.type = 'search';
    input.id = 'modelFilterFinder';
    input.placeholder = 'Type to narrow the list';
    input.setAttribute('aria-controls', select.id);
    input.setAttribute('aria-describedby', 'modelFilterFinderStatus');
    const status = document.createElement('p');
    status.id = 'modelFilterFinderStatus';
    status.className = 'form-text mb-1';
    status.setAttribute('role', 'status');
    wrapper.append(label, input, status);

    const normalize = value => value.trim().toLowerCase();
    const compact = value => normalize(value).replace(/[ -]+/g, '');
    const catalogLabel = select.parentElement.querySelector('label[for="modelFilter"]');
    select.parentElement.insertBefore(wrapper, catalogLabel || select);
    fasModelFinderStates.set(select, {options, wrapper});

    function render() {
        const selected = select.value;
        const needle = normalize(input.value);
        const shortNeedle = compact(input.value);
        const matches = new Set(choices.filter(option => {
            const label = normalize(option.textContent);
            return !needle || label.includes(needle) || (shortNeedle && compact(option.textContent).includes(shortNeedle));
        }));
        const fragment = document.createDocumentFragment();
        const retainedSelection = !!selected && choices.some(option => option.value === selected && !matches.has(option));
        options.forEach(option => {
            if (!option.value || option.value === selected || matches.has(option)) {
                fragment.appendChild(option);
            }
        });
        select.replaceChildren(fragment);
        select.value = selected; // Never select a search match or trigger navigation.
        status.textContent = `Showing ${matches.size} of ${choices.length} options.` +
            (retainedSelection ? ' Your selected option remains visible.' : '');
    }
    input.addEventListener('input', render);
    render();
}
