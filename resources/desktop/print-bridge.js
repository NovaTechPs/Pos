(() => {
    /** Copied markup loses what was typed, chosen or drawn on the page, so write it into the copy. */
    function copyLiveState(page, copy) {
        const selector = 'input, textarea, select, canvas';
        const copies = copy.querySelectorAll(selector);
        page.querySelectorAll(selector).forEach((field, index) => {
            const target = copies[index];
            if (!target || field.type === 'password' || field.type === 'file') return;
            if (field.tagName === 'CANVAS') {
                try {
                    const image = page.ownerDocument.createElement('img');
                    image.src = field.toDataURL();
                    image.className = field.className;
                    image.style.cssText = field.style.cssText;
                    target.replaceWith(image);
                } catch { /* A canvas with foreign images cannot be read. */ }
            } else if (field.tagName === 'SELECT') {
                Array.from(target.options).forEach((option, position) => option.toggleAttribute('selected', field.options[position]?.selected === true));
            } else if (field.tagName === 'TEXTAREA') target.textContent = field.value;
            else if (field.type === 'checkbox' || field.type === 'radio') target.toggleAttribute('checked', field.checked);
            else target.setAttribute('value', field.value);
        });
    }
    function install(target, sourceUrl) {
        try {
            if (target.__waslaPrintBridge) return;
            target.__waslaPrintBridge = true;
            target.print = async (options) => {
                target.dispatchEvent(new target.Event('beforeprint'));
                try {
                    const snapshot = target.document.documentElement.cloneNode(true);
                    copyLiveState(target.document.documentElement, snapshot);
                    snapshot.querySelectorAll('script, base, iframe, object, embed').forEach(node => node.remove());
                    snapshot.querySelectorAll('*').forEach(node => {
                        for (const attr of Array.from(node.attributes)) {
                            if (attr.name.startsWith('on')) node.removeAttribute(attr.name);
                        }
                    });
                    return await window.waslaDesktop.print({
                        pageUrl: sourceUrl || target.location.href,
                        wholePage: options?.wholePage === true,
                        html: '<!DOCTYPE html>' + snapshot.outerHTML,
                    });
                } catch (error) {
                    target.alert(error.message || 'تعذرت الطباعة.');
                } finally { target.dispatchEvent(new target.Event('afterprint')); }
            };
            const originalOpen = target.open.bind(target);
            target.open = (...args) => {
                const popup = originalOpen(...args);
                if (popup) install(popup, sourceUrl || target.location.href);
                return popup;
            };
            const watchFrames = () => {
                for (const frame of target.document.querySelectorAll('iframe')) {
                    const bind = () => { try { install(frame.contentWindow); } catch {} };
                    if (!frame.__waslaPrintWatched) {
                        frame.__waslaPrintWatched = true;
                        frame.addEventListener('load', bind);
                    }
                    bind();
                }
            };
            new target.MutationObserver(watchFrames).observe(target.document, { childList: true, subtree: true });
            watchFrames();
        } catch { /* Cross-origin frames retain their normal browser behavior. */ }
    }
    install(window);
})();
