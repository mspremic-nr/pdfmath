# PDF Math (pdfmath)

DokuWiki plugin that makes MathJax formulas and equation references appear in PDF exports
created with [dw2pdf](https://www.dokuwiki.org/plugin:dw2pdf).

dw2pdf builds the PDF on the server, where MathJax does not run, so formulas normally end up
as raw TeX. This plugin takes a picture of each formula in the browser, stores it on the
server, and inserts the pictures when a PDF is exported.

## Requirements

- DokuWiki with PHP 7.4 or newer
- [dw2pdf](https://www.dokuwiki.org/plugin:dw2pdf)
- A MathJax plugin that loads **MathJax 2** with **SVG output**
- Optional: [latexcaption](https://www.dokuwiki.org/plugin:latexcaption) for numbered figures
  and tables

## Installation

Copy this folder to `lib/plugins/pdfmath/` in your DokuWiki installation. The folder must be
named `pdfmath`.

## Usage

1. Log in with edit rights on the pages you want to export.
2. Open each page once and wait until all formulas are displayed. The pictures are uploaded
   in the background, so stay on the page for a few seconds.
3. Export the PDF with dw2pdf.

A formula only needs to be captured once. Later exports reuse the stored picture.

### Rendering many pages at once

Instead of opening every page by hand, open a page that links to all of them (for example
the sitemap), paste this into the browser console (F12) and keep the tab in the foreground
until it reports that it is done:

```js
(async function () {
    const root = document.querySelector('#dokuwiki__content') || document;
    const urls = [...new Set(
        [...root.querySelectorAll('a.wikilink1')].map(a => a.href.split('#')[0])
    )];

    const sleep = ms => new Promise(r => setTimeout(r, ms));
    const frame = document.createElement('iframe');
    frame.style.cssText = 'position:fixed; left:0; top:0; width:1200px; height:800px;'
        + ' opacity:0.01; pointer-events:none;';
    document.body.appendChild(frame);

    for (const [n, url] of urls.entries()) {
        await new Promise(r => { frame.onload = r; frame.src = url; });
        const win = frame.contentWindow;
        let idle = 0;
        for (let t = 0; t < 600 && idle < 10; t++) {
            await sleep(500);
            const hub = win.MathJax && win.MathJax.Hub;
            if (!hub) { if (t > 20) break; continue; }
            const q = hub.queue;
            const busy = q.pending || q.running || q.queue.length
                || (win.jQuery && win.jQuery.active);
            idle = busy ? 0 : idle + 1;
        }
        console.log(`${n + 1}/${urls.length} ${url}`);
    }
    frame.remove();
    console.log('pdfmath: all pages visited');
})();
```

## Supported syntax

| Syntax | Rendered as |
| --- | --- |
| `$$ ... $$`, `\[ ... \]`, `\begin{env} ... \end{env}` | Centred display formula |
| `$ ... $`, `\( ... \)` | Inline formula |
| `\ref{label}`, `\eqref{label}` | Equation number that links to the equation |

Text inside `<code>` and `<pre>` blocks is left untouched.

## How it works

- **Capture:** after MathJax has finished, `script.js` asks the server which formulas have no
  picture yet, converts those from SVG to PNG at 4x resolution and uploads them.
- **Storage:** pictures are saved in `data/meta/_pdfmath/`, named by a hash of the formula's
  TeX source. The same formula on several pages shares one picture.
- **Export:** `action.php` replaces every formula in the dw2pdf output with its picture. A
  formula without a picture is left as TeX.
- **Links:** each `\label{}` in a display formula gets an anchor, and each `\ref{}` or
  `\eqref{}` links to it.
- **latexcaption:** its counters are reset before each page is parsed, so figure and table
  numbers do not carry over between pages of one export.

Uploads require a valid security token and edit rights on the page. They are limited to PNG
files of at most 2 MB and TeX sources of at most 10 000 characters.

## Troubleshooting

| Symptom in the PDF | Cause | Fix |
| --- | --- | --- |
| Raw TeX instead of a formula | No picture stored yet | Open the page once as an editor, then export again |
| `???` or an outdated equation number | The picture was taken when the reference showed that value | Delete `data/meta/_pdfmath/`, open the pages again, export |
| Nothing changes after a fix | dw2pdf serves a cached PDF | Add `&purge=true` to the export URL |
| Reference is not clickable | The equation is not in the same PDF, or has no picture | Include the page and capture its formulas |

## Limitations

- Works with MathJax 2 and SVG output only.
- Equation numbers are snapshots. After adding, removing or reordering numbered equations,
  delete `data/meta/_pdfmath/` and capture the pages again.
- A reference inside a larger formula is part of that formula's picture and is not clickable.
- Labels should be unique across all pages of an export.

## License

GPL 3.0, see [LICENSE](LICENSE).
