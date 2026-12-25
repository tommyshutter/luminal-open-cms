# Third-party components

Luminal Open CMS is licensed under the Apache License 2.0 (see LICENSE and NOTICE). It ships the following
third-party code, each under its own licence. Facts below are taken from the headers of the shipped files.

| Component | Where | Licence | Copyright (as stated in the file) |
|---|---|---|---|
| Parsedown 1.7.4 | `includes/Parsedown.php` | MIT (upstream licence; the file header only points to a LICENSE file that is not shipped) | (c) Emanuil Rusev |
| QR Code Generator for JavaScript 1.4.4 | `admin/js/vendor/qrcode-generator-1.4.4.js` | MIT (named in the file header) | Copyright (c) 2009 Kazuhiko Arase. "QR Code" is a registered trademark of DENSO WAVE INCORPORATED |
| noUiSlider 15.7.1 | `admin/js/nouislider.min.js` | MIT (named in the file header) | Leong Jia Shun (year not stated in the file) |
| TipTap 3.30.5 (core, pm, starter-kit, extensions, extension-image, extension-typography and the extension packages StarterKit includes) bundled with ProseMirror (10 prosemirror-* packages), orderedmap, rope-sequence, w3c-keyname and linkifyjs 4.4.0 | `admin/modules/BlogManager/js/vendor/tiptap.bundle.min.js` | MIT (all 35 bundled packages; full texts in `admin/modules/BlogManager/js/vendor/THIRD-PARTY-LICENSES.txt`) | Copyright (c) 2025 Tiptap GmbH (TipTap); Copyright (C) 2015-2017 Marijn Haverbeke and others (ProseMirror packages); Copyright (C) 2016 Marijn Haverbeke (orderedmap, rope-sequence, w3c-keyname); Copyright (c) 2024 Nick Frasser (linkifyjs) |

Loaded by the visitor's or admin's browser from public CDNs when a page needs them, NOT shipped in this tree: Font Awesome (cdnjs), SortableJS (jsDelivr), the YouTube iframe API (only when a YouTube block is used).

Not determined from the files (please confirm before relying on them): the copyright year of noUiSlider and Parsedown. The standard MIT text follows and applies to the components marked MIT above.

## MIT License

Permission is hereby granted, free of charge, to any person obtaining a copy of this software and associated documentation files (the "Software"), to deal in the Software without restriction, including without limitation the rights to use, copy, modify, merge, publish, distribute, sublicense, and/or sell copies of the Software, and to permit persons to whom the Software is furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE SOFTWARE.
