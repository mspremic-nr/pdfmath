jQuery(function () {
    const SCALE = 4; // must match action.php
    const AJAX = DOKU_BASE + 'lib/exe/ajax.php';
    const canUpload = !!(window.JSINFO && JSINFO.pdfmath);

    function waitForMathJax(tries) {
        if (window.MathJax && MathJax.Hub && MathJax.Hub.Register) {
            MathJax.Hub.Register.MessageHook('New Math', function (msg) {
                const frame = document.getElementById(msg[1] + '-Frame');
                fixSize(frame && frame.querySelector('svg'));
            });
            // 'End' fires after the initial typeset, or immediately if that already happened
            MathJax.Hub.Register.StartupHook('End', function () {
                document.querySelectorAll('.MathJax_SVG > svg').forEach(fixSize);
                if (canUpload) MathJax.Hub.Queue(collect);
            });
        } else if (tries < 50) {
            setTimeout(function () { waitForMathJax(tries + 1); }, 200);
        }
    }

    // Bootstrap template CSS overrides SVG size attributes; inline !important wins
    function fixSize(svg) {
        if (!svg || !svg.getAttribute('width') || !svg.getAttribute('height')) return;
        svg.style.setProperty('width', svg.getAttribute('width'), 'important');
        svg.style.setProperty('height', svg.getAttribute('height'), 'important');
        svg.style.setProperty('max-width', 'none', 'important');
    }

    function collect() {
        const items = [];
        MathJax.Hub.getAllJax().forEach(function (jax) {
            const frame = document.getElementById(jax.inputID + '-Frame');
            const svg = frame && frame.querySelector('svg');
            if (svg && svg.getBoundingClientRect().width > 0) {
                items.push({tex: jax.originalText, display: jax.root.Get('display') === 'block', svg: svg});
            }
        });
        if (!items.length) return;

        jQuery.post(AJAX, {
            call: 'pdfmath_missing',
            id: JSINFO.id,
            sectok: JSINFO.pdfmath_sectok,
            formulas: JSON.stringify(items.map(function (i) { return {tex: i.tex, display: i.display}; }))
        }, function (missing) {
            missing.forEach(function (idx) { upload(items[idx]); });
        }, 'json');
    }

    function upload(item) {
        svgToPng(item.svg).then(function (png) {
            jQuery.post(AJAX, {
                call: 'pdfmath_store',
                id: JSINFO.id,
                sectok: JSINFO.pdfmath_sectok,
                tex: item.tex,
                display: item.display ? 1 : 0,
                png: png
            });
        });
    }

    // MathJax 2 keeps glyph shapes in a shared hidden <defs>; copy the used ones into the clone
    function standalone(svg) {
        const clone = svg.cloneNode(true);
        const defs = document.createElementNS('http://www.w3.org/2000/svg', 'defs');
        clone.querySelectorAll('use').forEach(function (use) {
            const ref = use.getAttribute('href') || use.getAttribute('xlink:href') || '';
            const id = ref.charAt(0) === '#' ? ref.slice(1) : '';
            if (id && !clone.querySelector('[id="' + id + '"]') && !defs.querySelector('[id="' + id + '"]')) {
                const glyph = document.getElementById(id);
                if (glyph) defs.appendChild(glyph.cloneNode(true));
            }
        });
        clone.insertBefore(defs, clone.firstChild);
        return clone;
    }

    function svgToPng(svg) {
        const rect = svg.getBoundingClientRect();
        const clone = standalone(svg);
        clone.removeAttribute('style');
        clone.setAttribute('width', rect.width);
        clone.setAttribute('height', rect.height);
        clone.setAttribute('color', '#000');
        const xml = new XMLSerializer().serializeToString(clone);

        return new Promise(function (resolve, reject) {
            const img = new Image();
            img.onload = function () {
                const canvas = document.createElement('canvas');
                canvas.width = Math.ceil(rect.width * SCALE);
                canvas.height = Math.ceil(rect.height * SCALE);
                canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
                resolve(canvas.toDataURL('image/png'));
            };
            img.onerror = reject;
            img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(xml);
        });
    }

    waitForMathJax(0);
});