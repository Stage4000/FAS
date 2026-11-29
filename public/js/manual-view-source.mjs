// Prototype document source for the existing book renderer; no PDF transport.
const maxPages = 5000;
const maxAssetBytes = 2_000_000;
const positive = (x, max) => Number.isSafeInteger(x) && x >= 1 && x <= max;

export function viewDocument(manualId, manifest, {
  siteOrigin, fetchImpl = fetch, decode = createImageBitmap, mode = 1800,
} = {}) {
  if (!positive(manualId, Number.MAX_SAFE_INTEGER) || !Array.isArray(manifest?.pages) ||
      !positive(manifest.pages.length, maxPages) || manifest.complete !== true ||
      ![960, 1800].includes(mode)) throw new Error("Invalid view manifest");
  const site = new URL(siteOrigin);
  if (site.protocol !== "https:" && site.hostname !== "localhost" && site.hostname !== "127.0.0.1")
    throw new Error("Invalid site origin");
  const requestOptions = {credentials:"same-origin", redirect:"error", cache:"no-store"};
  const controllers = new Set();
  let closed = false;
  const utf8Length = text => new TextEncoder().encode(text).length;
  const requestJson = async (params, signal) => {
    if (closed) throw new Error('Reader closed');
    signal?.throwIfAborted();
    const controller = new AbortController();
    const abort = () => controller.abort();
    signal?.addEventListener('abort', abort, {once:true});
    controllers.add(controller);
    try {
      const url = new URL('/manuals/text.php', site.origin);
      url.searchParams.set('id', String(manualId));
      for (const [key, value] of Object.entries(params)) url.searchParams.set(key, String(value));
      const response = await fetchImpl(url.href, {...requestOptions, signal:controller.signal});
      if (!response.ok || response.headers.get('Content-Type')?.split(';')[0] !== 'application/json') {
        response.body?.cancel?.().catch(() => {});
        throw new Error('Reviewed text unavailable');
      }
      const length = response.headers.get('Content-Length');
      if (length !== null && !positive(Number(length), 262144)) {
        response.body?.cancel?.().catch(() => {});
        throw new Error('Invalid text response length');
      }
      let raw;
      if (response.body?.getReader) {
        const reader = response.body.getReader(), chunks = [];
        let bytes = 0;
        try {
          for (;;) {
            const {done, value} = await reader.read();
            if (done) break;
            bytes += value.byteLength;
            if (bytes > 262144) { await reader.cancel(); throw new Error('Text response too large'); }
            chunks.push(value);
          }
          const all = new Uint8Array(bytes); let offset = 0;
          for (const chunk of chunks) { all.set(chunk, offset); offset += chunk.byteLength; }
          raw = new TextDecoder('utf-8', {fatal:true}).decode(all);
        } finally { reader.releaseLock(); }
      } else {
        raw = await response.text();
        if (utf8Length(raw) > 262144) throw new Error('Text response too large');
      }
      controller.signal.throwIfAborted();
      return JSON.parse(raw);
    } finally {
      signal?.removeEventListener('abort', abort);
      controllers.delete(controller);
    }
  };
  const storedPages = manifest.pages.map((geometry, index) => {
    const {width,height} = geometry ?? {};
    if (!positive(width, 1800) || !positive(height, 1800)) throw new Error("Invalid page geometry");
    // Only same-origin numeric, fixed-format requests. No URL is read from the manifest.
    const url = new URL(`/manuals/page.php?id=${manualId}&page=${index+1}&size=${mode}`, site.origin);
    return {
      getViewport({scale}) {
        if (!Number.isFinite(scale) || scale <= 0) throw new Error("Invalid page scale");
        return {width:width*scale,height:height*scale};
      },
      async getTextContent() {
        if (manifest.text_available !== true) return {items:[]};
        const result = await requestJson({page:index + 1});
        if (result.page !== index + 1 || typeof result.text !== 'string' || utf8Length(result.text) > 32768)
          throw new Error('Invalid page text');
        return {items:result.text ? [{str:result.text, hasEOL:true}] : []};
      },
      render({canvasContext, viewport, transform}) {
        if (closed) throw new Error("Reader closed");
        const controller = new AbortController();
        controllers.add(controller);
        const promise = (async()=>{
          let bitmap;
          try {
            const response = await fetchImpl(url.href, {...requestOptions, signal:controller.signal});
            if (!response.ok || response.headers.get("Content-Type") !== "image/webp")
              throw new Error("Rendered page unavailable");
            const length = response.headers.get("Content-Length");
            if (length !== null && !positive(Number(length), maxAssetBytes))
              throw new Error("Invalid page length");
            const blob = await response.blob();
            if (!positive(blob.size, maxAssetBytes)) throw new Error("Invalid page data");
            controller.signal.throwIfAborted();
            bitmap = await decode(blob);
            controller.signal.throwIfAborted();
            if (!positive(bitmap.width, mode) || !positive(bitmap.height, mode) ||
                Math.abs(bitmap.width/bitmap.height - width/height) > .01)
              throw new Error("Rendered page geometry mismatch");
            canvasContext.save();
            try {
              if (transform) canvasContext.setTransform(...transform);
              canvasContext.drawImage(bitmap,0,0,viewport.width,viewport.height);
            } finally { canvasContext.restore(); }
          } finally {
            bitmap?.close?.();
            controllers.delete(controller);
          }
        })();
        return {promise, cancel:()=>controller.abort()};
      },
    };
  });
  return {
    numPages:storedPages.length,
    async getPage(number) {
      if (closed || !positive(number, storedPages.length)) throw new Error("Page unavailable");
      return storedPages[number-1];
    },
    async getOutline() {
      if (manifest.outline_available !== true) return [];
      const result = await requestJson({outline:1});
      if (!Array.isArray(result.outline) || result.outline.length > 500) throw new Error('Invalid outline');
      return result.outline.map(entry => {
        if (!positive(entry?.page, storedPages.length) || typeof entry.title !== 'string' ||
            !entry.title.trim() || utf8Length(entry.title) > 200) throw new Error('Invalid outline destination');
        return {title:entry.title, dest:[entry.page - 1]};
      });
    },
    async findText(term, {signal} = {}) {
      if (manifest.text_available !== true || typeof term !== 'string' || !term.trim() || Array.from(term).length > 100 || utf8Length(term) > 400)
        throw new Error('Reviewed search unavailable');
      const result = await requestJson({q:term}, signal);
      if (!Array.isArray(result.matches) || result.matches.length > 50 || typeof result.truncated !== 'boolean')
        throw new Error('Invalid search results');
      return {truncated:result.truncated, matches:result.matches.map(hit => {
        if (!positive(hit?.page, storedPages.length) || typeof hit.excerpt !== 'string' ||
            hit.excerpt.length > 480 || utf8Length(hit.excerpt) > 1024) throw new Error('Invalid search match');
        return {page:hit.page, excerpt:hit.excerpt};
      })};
    },
    destroy() {
      closed = true;
      for (const controller of controllers) controller.abort();
      controllers.clear();
    },
  };
}
