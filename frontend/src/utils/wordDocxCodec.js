import JSZip from 'jszip';
import mammoth from 'mammoth';

const WORD_HIGHLIGHT_MAP = {
  yellow: '#fef08a',
  green: '#bbf7d0',
  cyan: '#bae6fd',
  magenta: '#fbcfe8',
  blue: '#bfdbfe',
  red: '#fecaca',
  darkBlue: '#1e3a8a',
  darkCyan: '#155e75',
  darkGreen: '#166534',
  darkMagenta: '#86198f',
  darkRed: '#991b1b',
  darkYellow: '#fde047',
  darkGray: '#94a3b8',
  lightGray: '#e2e8f0',
  black: '#0f172a',
};

const CSS_COLOR_NAME_MAP = {
  black: '000000',
  white: 'FFFFFF',
  red: 'DC2626',
  blue: '2563EB',
  green: '16A34A',
  yellow: 'FACC15',
  orange: 'EA580C',
  purple: '7C3AED',
  pink: 'EC4899',
  cyan: '0891B2',
  gray: '64748B',
  grey: '64748B',
};

function escapeHtml(str) {
  return String(str ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

function escapeXml(str) {
  return String(str ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&apos;');
}

function normalizeColorToHex6(raw) {
  if (!raw) return null;
  const s = String(raw).trim();
  if (!s || s.toLowerCase() === 'auto' || s.toLowerCase() === 'transparent' || s.toLowerCase() === 'none') {
    return null;
  }
  if (/^#[0-9a-f]{6}$/i.test(s)) return s.slice(1).toUpperCase();
  if (/^[0-9a-f]{6}$/i.test(s)) return s.toUpperCase();
  if (/^#[0-9a-f]{3}$/i.test(s)) {
    const [, r, g, b] = s;
    return `${r}${r}${g}${g}${b}${b}`.toUpperCase();
  }
  const rgbMatch = s.match(/^rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)/i);
  if (rgbMatch) {
    const toHex = (n) => Math.max(0, Math.min(255, Number(n))).toString(16).padStart(2, '0');
    return `${toHex(rgbMatch[1])}${toHex(rgbMatch[2])}${toHex(rgbMatch[3])}`.toUpperCase();
  }
  const named = CSS_COLOR_NAME_MAP[s.toLowerCase()];
  return named || null;
}

function getDirectChildren(el, tagLocalName) {
  if (!el) return [];
  const res = [];
  for (let i = 0; i < el.childNodes.length; i++) {
    const ch = el.childNodes[i];
    if (ch.nodeType === 1) {
      const local = ch.localName || ch.nodeName.replace(/^.*:/, '');
      if (local === tagLocalName) res.push(ch);
    }
  }
  return res;
}

function getDirectChild(el, tagLocalName) {
  return getDirectChildren(el, tagLocalName)[0] || null;
}

function getWordAttr(el, attrName) {
  if (!el) return null;
  return el.getAttribute(`w:${attrName}`) || el.getAttribute(attrName) || null;
}

function isWordFlagOn(prEl, tagName) {
  const el = getDirectChild(prEl, tagName);
  if (!el) return false;
  const val = getWordAttr(el, 'val');
  return val === null || val === '' || val === '1' || val === 'true' || val === 'on';
}

function buildNumberingKindMap(numberingXml) {
  const map = {}; // numId -> 'ul' | 'ol'
  if (!numberingXml) return map;
  try {
    const parser = new DOMParser();
    const doc = parser.parseFromString(numberingXml, 'text/xml');
    const abstractFormats = {};
    Array.from(doc.getElementsByTagName('*')).forEach((el) => {
      const local = el.localName || el.nodeName.replace(/^.*:/, '');
      if (local === 'abstractNum') {
        const id = getWordAttr(el, 'abstractNumId');
        const lvl = getDirectChild(el, 'lvl');
        const numFmt = getDirectChild(lvl, 'numFmt');
        const fmtVal = getWordAttr(numFmt, 'val') || 'bullet';
        if (id !== null) {
          abstractFormats[id] = fmtVal === 'bullet' ? 'ul' : 'ol';
        }
      }
    });
    Array.from(doc.getElementsByTagName('*')).forEach((el) => {
      const local = el.localName || el.nodeName.replace(/^.*:/, '');
      if (local === 'num') {
        const numId = getWordAttr(el, 'numId');
        const absRef = getDirectChild(el, 'abstractNumId');
        const absId = getWordAttr(absRef, 'val');
        if (numId !== null) {
          map[numId] = abstractFormats[absId] || 'ul';
        }
      }
    });
  } catch {
    // Abaikan error numbering
  }
  return map;
}

function buildStyleMapInfo(stylesXml) {
  const info = {}; // styleId -> { name, tag }
  if (!stylesXml) return info;
  try {
    const parser = new DOMParser();
    const doc = parser.parseFromString(stylesXml, 'text/xml');
    Array.from(doc.getElementsByTagName('*')).forEach((el) => {
      const local = el.localName || el.nodeName.replace(/^.*:/, '');
      if (local === 'style') {
        const styleId = getWordAttr(el, 'styleId');
        const nameEl = getDirectChild(el, 'name');
        const name = (getWordAttr(nameEl, 'val') || styleId || '').toLowerCase();
        const pPr = getDirectChild(el, 'pPr');
        const outlineEl = getDirectChild(pPr, 'outlineLvl');
        const outlineVal = getWordAttr(outlineEl, 'val');

        let tag = null;
        if (name.includes('heading 1') || name.includes('judul 1') || name.includes('tajuk 1') || name === 'title' || name === 'judul' || outlineVal === '0') {
          tag = 'h1';
        } else if (name.includes('heading 2') || name.includes('judul 2') || name.includes('tajuk 2') || name === 'subtitle' || name === 'subjudul' || outlineVal === '1') {
          tag = 'h2';
        } else if (name.includes('heading 3') || name.includes('judul 3') || name.includes('tajuk 3') || outlineVal === '2') {
          tag = 'h3';
        } else if (name.includes('heading 4') || outlineVal === '3') {
          tag = 'h4';
        } else if (name.includes('quote')) {
          tag = 'blockquote';
        }
        if (styleId) {
          info[styleId] = { name, tag };
        }
      }
    });
  } catch {
    // Abaikan error styles
  }
  return info;
}

function parseWordRun(rEl) {
  const rPr = getDirectChild(rEl, 'rPr');
  let html = '';

  for (let i = 0; i < rEl.childNodes.length; i++) {
    const ch = rEl.childNodes[i];
    if (ch.nodeType !== 1) continue;
    const local = ch.localName || ch.nodeName.replace(/^.*:/, '');
    if (local === 't' || local === 'delText') {
      html += escapeHtml(ch.textContent || '');
    } else if (local === 'br' || local === 'cr') {
      html += '<br>';
    } else if (local === 'tab') {
      html += '    ';
    }
  }

  if (!html) return '';
  if (!rPr) return html;

  const spanStyles = [];
  const colorEl = getDirectChild(rPr, 'color');
  const colorHex = normalizeColorToHex6(getWordAttr(colorEl, 'val'));
  if (colorHex) {
    spanStyles.push(`color: #${colorHex}`);
  }

  const szEl = getDirectChild(rPr, 'sz');
  const szVal = getWordAttr(szEl, 'val');
  if (szVal && !Number.isNaN(Number(szVal))) {
    const pt = Math.round((Number(szVal) / 2) * 10) / 10;
    if (pt >= 7 && pt <= 72) {
      spanStyles.push(`font-size: ${pt}pt`);
    }
  }

  const rFonts = getDirectChild(rPr, 'rFonts');
  const fontName = getWordAttr(rFonts, 'ascii') || getWordAttr(rFonts, 'hAnsi') || getWordAttr(rFonts, 'cs');
  if (fontName) {
    spanStyles.push(`font-family: '${fontName.replace(/'/g, '')}', sans-serif`);
  }

  if (spanStyles.length > 0) {
    html = `<span style="${spanStyles.join('; ')}">${html}</span>`;
  }

  const hlEl = getDirectChild(rPr, 'highlight');
  const shdEl = getDirectChild(rPr, 'shd');
  let hlColor = null;
  if (hlEl) {
    const val = getWordAttr(hlEl, 'val');
    if (val && val !== 'none') {
      hlColor = WORD_HIGHLIGHT_MAP[val] || (normalizeColorToHex6(val) ? `#${normalizeColorToHex6(val)}` : '#fef08a');
    }
  }
  if (!hlColor && shdEl) {
    const fill = normalizeColorToHex6(getWordAttr(shdEl, 'fill'));
    if (fill) {
      hlColor = `#${fill}`;
    }
  }
  if (hlColor) {
    html = `<mark data-color="${hlColor}" style="background-color: ${hlColor}">${html}</mark>`;
  }

  const vertEl = getDirectChild(rPr, 'vertAlign');
  const vertVal = getWordAttr(vertEl, 'val');
  if (vertVal === 'superscript') html = `<sup>${html}</sup>`;
  else if (vertVal === 'subscript') html = `<sub>${html}</sub>`;

  if (isWordFlagOn(rPr, 'strike') || isWordFlagOn(rPr, 'dstrike')) html = `<s>${html}</s>`;
  const uEl = getDirectChild(rPr, 'u');
  if (uEl && getWordAttr(uEl, 'val') !== 'none') html = `<u>${html}</u>`;
  if (isWordFlagOn(rPr, 'i')) html = `<em>${html}</em>`;
  if (isWordFlagOn(rPr, 'b')) html = `<strong>${html}</strong>`;

  return html;
}

function parseWordParagraph(pEl, stylesInfo, numberingMap) {
  const pPr = getDirectChild(pEl, 'pPr');
  let innerHtml = '';

  for (let i = 0; i < pEl.childNodes.length; i++) {
    const ch = pEl.childNodes[i];
    if (ch.nodeType !== 1) continue;
    const local = ch.localName || ch.nodeName.replace(/^.*:/, '');
    if (local === 'r') {
      innerHtml += parseWordRun(ch);
    } else if (local === 'hyperlink') {
      getDirectChildren(ch, 'r').forEach((r) => {
        innerHtml += parseWordRun(r);
      });
    } else if (local === 'ins') {
      getDirectChildren(ch, 'r').forEach((r) => {
        innerHtml += parseWordRun(r);
      });
    }
  }

  let tag = 'p';
  let listType = null;
  const attrs = [];
  const styles = [];

  if (pPr) {
    const pStyleEl = getDirectChild(pPr, 'pStyle');
    const styleId = getWordAttr(pStyleEl, 'val');
    if (styleId && stylesInfo[styleId]?.tag) {
      tag = stylesInfo[styleId].tag;
    } else if (styleId) {
      const sLow = styleId.toLowerCase();
      if (sLow === 'heading1' || sLow === 'title') tag = 'h1';
      else if (sLow === 'heading2' || sLow === 'subtitle') tag = 'h2';
      else if (sLow === 'heading3') tag = 'h3';
      else if (sLow === 'heading4') tag = 'h4';
    }

    const outlineEl = getDirectChild(pPr, 'outlineLvl');
    const outVal = getWordAttr(outlineEl, 'val');
    if (outVal === '0') tag = 'h1';
    else if (outVal === '1') tag = 'h2';
    else if (outVal === '2') tag = 'h3';
    else if (outVal === '3') tag = 'h4';

    const numPr = getDirectChild(pPr, 'numPr');
    if (numPr) {
      const numIdEl = getDirectChild(numPr, 'numId');
      const numId = getWordAttr(numIdEl, 'val');
      if (numId && numId !== '0') {
        listType = numberingMap[numId] || 'ul';
      }
    }

    const jcEl = getDirectChild(pPr, 'jc');
    const jcVal = getWordAttr(jcEl, 'val');
    if (jcVal) {
      const mapped = jcVal === 'both' ? 'justify' : jcVal;
      if (['left', 'center', 'right', 'justify'].includes(mapped) && mapped !== 'left') {
        styles.push(`text-align: ${mapped}`);
      }
    }

    const indEl = getDirectChild(pPr, 'ind');
    const indLeft = getWordAttr(indEl, 'left') || getWordAttr(indEl, 'start');
    if (indLeft && !Number.isNaN(Number(indLeft)) && !listType) {
      const level = Math.min(6, Math.round(Number(indLeft) / 720));
      if (level > 0) {
        attrs.push(`data-indent="${level}"`);
        styles.push(`margin-left: ${level * 1.5}rem`);
      }
    }

    const shdEl = getDirectChild(pPr, 'shd');
    const pFill = normalizeColorToHex6(getWordAttr(shdEl, 'fill'));
    if (pFill) {
      attrs.push(`data-shading="#${pFill}"`);
      styles.push(`background-color: #${pFill}`);
    }
  }

  if (styles.length > 0) {
    attrs.push(`style="${styles.join('; ')}"`);
  }
  const attrStr = attrs.length ? ' ' + attrs.join(' ') : '';
  const body = innerHtml || '<br>';

  if (listType) {
    return {
      isList: true,
      listType,
      html: `<li><p${attrStr}>${body}</p></li>`,
    };
  }
  return {
    isList: false,
    html: `<${tag}${attrStr}>${body}</${tag}>`,
  };
}

function parseWordTable(tblEl, stylesInfo, numberingMap) {
  const rows = getDirectChildren(tblEl, 'tr');
  if (!rows.length) return '';
  let tableHtml = '<table><tbody>';

  rows.forEach((trEl, rIdx) => {
    const trPr = getDirectChild(trEl, 'trPr');
    const isHeaderRow = rIdx === 0 || isWordFlagOn(trPr, 'tblHeader');
    const cellTag = isHeaderRow ? 'th' : 'td';
    tableHtml += '<tr>';
    getDirectChildren(trEl, 'tc').forEach((tcEl) => {
      const tcPr = getDirectChild(tcEl, 'tcPr');
      const tcShd = getDirectChild(tcPr, 'shd');
      const fillHex = normalizeColorToHex6(getWordAttr(tcShd, 'fill'));
      const gridSpanEl = getDirectChild(tcPr, 'gridSpan');
      const colspan = Number(getWordAttr(gridSpanEl, 'val')) || 1;
      const cellAttrs = [];
      if (fillHex) {
        cellAttrs.push(`data-bg="#${fillHex}"`);
        cellAttrs.push(`style="background-color: #${fillHex}"`);
      }
      if (colspan > 1) {
        cellAttrs.push(`colspan="${colspan}"`);
      }
      const attrStr = cellAttrs.length ? ' ' + cellAttrs.join(' ') : '';
      let cellInner = '';
      getDirectChildren(tcEl, 'p').forEach((pEl) => {
        const res = parseWordParagraph(pEl, stylesInfo, numberingMap);
        cellInner += res.isList ? `<${res.listType}>${res.html}</${res.listType}>` : res.html;
      });
      tableHtml += `<${cellTag}${attrStr}>${cellInner || '<p></p>'}</${cellTag}>`;
    });
    tableHtml += '</tr>';
  });

  tableHtml += '</tbody></table>';
  return tableHtml;
}

/**
 * Parse dokumen .docx menjadi HTML kaya agar warna huruf, block text/stabilo, perataan, dan tabel tetap terjaga saat dibuka di editor Web.
 */
export async function parseDocxRichHtml(arrayBuffer, docxStyleMap = []) {
  try {
    const zip = await JSZip.loadAsync(arrayBuffer);

    let headerHtml = '';
    const headerFiles = Object.keys(zip.files).filter((name) => /^word\/header\d*\.xml$/i.test(name));
    if (headerFiles.length) {
      const parser = new DOMParser();
      const collected = [];
      for (const hName of headerFiles) {
        const xml = await zip.files[hName].async('text');
        const doc = parser.parseFromString(xml, 'text/xml');
        Array.from(doc.getElementsByTagName('*')).forEach((p) => {
          const local = p.localName || p.nodeName.replace(/^.*:/, '');
          if (local !== 'p') return;
          const texts = [];
          Array.from(p.getElementsByTagName('*')).forEach((t) => {
            if ((t.localName || t.nodeName.replace(/^.*:/, '')) === 't') {
              texts.push(t.textContent || '');
            }
          });
          const str = texts.join('').trim();
          if (str && !collected.includes(str)) collected.push(str);
        });
      }
      if (collected.length) {
        headerHtml = `<p class="docx-header-line"><strong>[HEADER DOKUMEN]</strong> ${escapeHtml(collected.join(' • '))}</p>`;
      }
    }

    const docFile = zip.files['word/document.xml'];
    if (docFile) {
      const docXml = await docFile.async('text');
      const stylesXml = zip.files['word/styles.xml'] ? await zip.files['word/styles.xml'].async('text') : '';
      const numberingXml = zip.files['word/numbering.xml'] ? await zip.files['word/numbering.xml'].async('text') : '';

      const stylesInfo = buildStyleMapInfo(stylesXml);
      const numberingMap = buildNumberingKindMap(numberingXml);

      const parser = new DOMParser();
      const xmlDoc = parser.parseFromString(docXml, 'text/xml');
      const docRoot = xmlDoc.documentElement;
      const bodyEl = getDirectChild(docRoot, 'body');

      if (bodyEl) {
        const chunks = [];
        let activeListType = null;
        let listItems = [];

        const flushList = () => {
          if (activeListType && listItems.length) {
            chunks.push(`<${activeListType}>${listItems.join('')}</${activeListType}>`);
          }
          activeListType = null;
          listItems = [];
        };

        for (let i = 0; i < bodyEl.childNodes.length; i++) {
          const ch = bodyEl.childNodes[i];
          if (ch.nodeType !== 1) continue;
          const local = ch.localName || ch.nodeName.replace(/^.*:/, '');

          if (local === 'p') {
            const parsed = parseWordParagraph(ch, stylesInfo, numberingMap);
            if (parsed.isList) {
              if (activeListType && activeListType !== parsed.listType) {
                flushList();
              }
              activeListType = parsed.listType;
              listItems.push(parsed.html);
            } else {
              flushList();
              chunks.push(parsed.html);
            }
          } else if (local === 'tbl') {
            flushList();
            chunks.push(parseWordTable(ch, stylesInfo, numberingMap));
          }
        }
        flushList();

        const rawXmlHtml = chunks.join('');
        if (rawXmlHtml.trim()) {
          const cleanBody = rawXmlHtml
            .replace(/(<p[^>]*>(\s*(&nbsp;|<br\s*\/?>)?\s*)*<\/p>\s*){2,}/gi, '<p></p>')
            .trim();
          return headerHtml ? (headerHtml + cleanBody) : cleanBody;
        }
      }
    }
  } catch (err) {
    console.warn('Rich OOXML parser fallback ke Mammoth:', err);
  }

  const result = await mammoth.convertToHtml({ arrayBuffer }, { styleMap: docxStyleMap });
  const rawBody = result.value || '<p></p>';
  return rawBody
    .replace(/(<p[^>]*>(\s*(&nbsp;|<br\s*\/?>)?\s*)*<\/p>\s*){2,}/gi, '<p></p>')
    .trim();
}

// ─── HTML Editor -> Genuine OOXML .docx Generator ─────────────────────────────

function serializeRunXml(text, fmt) {
  const parts = [];
  if (fmt.fontFamily) {
    const cleanFont = escapeXml(fmt.fontFamily.replace(/['"]/g, '').split(',')[0].trim());
    parts.push(`<w:rFonts w:ascii="${cleanFont}" w:hAnsi="${cleanFont}" w:cs="${cleanFont}"/>`);
  }
  if (fmt.bold) parts.push('<w:b/>');
  if (fmt.italic) parts.push('<w:i/>');
  if (fmt.underline) parts.push('<w:u w:val="single"/>');
  if (fmt.strike) parts.push('<w:strike/>');
  if (fmt.color) parts.push(`<w:color w:val="${fmt.color}"/>`);
  if (fmt.fontSize) {
    const halfPts = Math.round(fmt.fontSize * 2);
    parts.push(`<w:sz w:val="${halfPts}"/><w:szCs w:val="${halfPts}"/>`);
  }
  if (fmt.highlight) {
    parts.push(`<w:shd w:val="clear" w:color="auto" w:fill="${fmt.highlight}"/>`);
  }
  if (fmt.sub) parts.push('<w:vertAlign w:val="subscript"/>');
  else if (fmt.sup) parts.push('<w:vertAlign w:val="superscript"/>');

  const rPr = parts.length ? `<w:rPr>${parts.join('')}</w:rPr>` : '';
  const cleanText = String(text ?? '').replace(/\t/g, '    ');
  return `<w:r>${rPr}<w:t xml:space="preserve">${escapeXml(cleanText)}</w:t></w:r>`;
}

function collectInlineRuns(node, baseFmt = {}) {
  const runs = [];
  for (let i = 0; i < node.childNodes.length; i++) {
    const child = node.childNodes[i];
    if (child.nodeType === 3) {
      const txt = child.nodeValue || '';
      if (txt) runs.push(serializeRunXml(txt, baseFmt));
      continue;
    }
    if (child.nodeType !== 1) continue;

    const tag = child.tagName.toLowerCase();
    if (tag === 'br') {
      runs.push('<w:r><w:br/></w:r>');
      continue;
    }

    const nextFmt = { ...baseFmt };
    if (tag === 'strong' || tag === 'b') nextFmt.bold = true;
    else if (tag === 'em' || tag === 'i') nextFmt.italic = true;
    else if (tag === 'u') nextFmt.underline = true;
    else if (tag === 's' || tag === 'strike' || tag === 'del') nextFmt.strike = true;
    else if (tag === 'sub') nextFmt.sub = true;
    else if (tag === 'sup') nextFmt.sup = true;
    else if (tag === 'code') {
      nextFmt.fontFamily = 'Consolas';
      nextFmt.color = nextFmt.color || 'B91C1C';
      nextFmt.highlight = nextFmt.highlight || 'F1F5F9';
    } else if (tag === 'mark') {
      const bg = normalizeColorToHex6(child.getAttribute('data-color') || child.style?.backgroundColor);
      if (bg) nextFmt.highlight = bg;
    }

    const st = child.style || {};
    const cHex = normalizeColorToHex6(st.color || child.getAttribute('color'));
    if (cHex) nextFmt.color = cHex;
    const bgHex = normalizeColorToHex6(st.backgroundColor);
    if (bgHex) nextFmt.highlight = bgHex;
    if (st.fontFamily) nextFmt.fontFamily = st.fontFamily;
    if (st.fontSize) {
      const fs = parseFloat(st.fontSize);
      if (!Number.isNaN(fs) && fs >= 7 && fs <= 72) {
        nextFmt.fontSize = fs;
      }
    }

    runs.push(...collectInlineRuns(child, nextFmt));
  }
  return runs;
}

function serializeParagraphXml(el, extraOpts = {}) {
  const tag = el.tagName.toLowerCase();
  const pPrParts = [];

  const styleName = extraOpts.pStyle || (
    tag === 'h1' ? 'Heading1'
    : tag === 'h2' ? 'Heading2'
    : tag === 'h3' ? 'Heading3'
    : tag === 'h4' ? 'Heading4'
    : null
  );
  if (styleName) {
    pPrParts.push(`<w:pStyle w:val="${styleName}"/>`);
  }

  if (extraOpts.listType) {
    const numId = extraOpts.listType === 'ol' ? '2' : '1';
    pPrParts.push(`<w:numPr><w:ilvl w:val="0"/><w:numId w:val="${numId}"/></w:numPr>`);
  }

  const textAlign = el.style?.textAlign;
  if (textAlign && ['left', 'center', 'right', 'justify'].includes(textAlign)) {
    const jc = textAlign === 'justify' ? 'both' : textAlign;
    pPrParts.push(`<w:jc w:val="${jc}"/>`);
  }

  const indentLvl = Number(el.getAttribute('data-indent') || 0);
  if (indentLvl > 0) {
    pPrParts.push(`<w:ind w:left="${indentLvl * 480}"/>`);
  }

  const lh = el.style?.lineHeight ? parseFloat(el.style.lineHeight) : null;
  if (lh && !Number.isNaN(lh)) {
    const wLine = Math.round(lh * 240);
    pPrParts.push(`<w:spacing w:line="${wLine}" w:lineRule="auto" w:after="100"/>`);
  } else {
    pPrParts.push('<w:spacing w:after="100"/>');
  }

  const pShading = normalizeColorToHex6(el.getAttribute('data-shading') || el.style?.backgroundColor || extraOpts.shadingColor);
  if (pShading) {
    pPrParts.push(`<w:shd w:val="clear" w:color="auto" w:fill="${pShading}"/>`);
  }

  if (extraOpts.isQuote) {
    pPrParts.push('<w:pBdr><w:left w:val="single" w:sz="18" w:space="8" w:color="2563EB"/></w:pBdr>');
    pPrParts.push('<w:ind w:left="360"/>');
  }

  const baseFmt = {};
  if (tag === 'h1') { baseFmt.bold = true; baseFmt.fontSize = 16; baseFmt.color = '0F172A'; }
  else if (tag === 'h2') { baseFmt.bold = true; baseFmt.fontSize = 13.5; baseFmt.color = '1E293B'; }
  else if (tag === 'h3') { baseFmt.bold = true; baseFmt.fontSize = 12; baseFmt.color = '334155'; }
  else if (tag === 'h4') { baseFmt.bold = true; baseFmt.fontSize = 11; baseFmt.color = '334155'; }
  if (extraOpts.isQuote) { baseFmt.italic = true; baseFmt.color = '475569'; }

  const pPr = pPrParts.length ? `<w:pPr>${pPrParts.join('')}</w:pPr>` : '';
  const runs = collectInlineRuns(el, baseFmt);
  return `<w:p>${pPr}${runs.join('')}</w:p>`;
}

function serializeBlocksToWordXml(container) {
  const xmlParts = [];
  for (let i = 0; i < container.childNodes.length; i++) {
    const ch = container.childNodes[i];
    if (ch.nodeType === 3) {
      const txt = (ch.nodeValue || '').trim();
      if (txt) {
        xmlParts.push(`<w:p>${serializeRunXml(txt, {})}</w:p>`);
      }
      continue;
    }
    if (ch.nodeType !== 1) continue;

    const tag = ch.tagName.toLowerCase();
    if (tag === 'h1' || tag === 'h2' || tag === 'h3' || tag === 'h4' || tag === 'p') {
      xmlParts.push(serializeParagraphXml(ch));
    } else if (tag === 'blockquote') {
      const innerParagraphs = ch.querySelectorAll('p, h1, h2, h3, h4');
      if (innerParagraphs.length) {
        innerParagraphs.forEach((p) => {
          xmlParts.push(serializeParagraphXml(p, { isQuote: true, shadingColor: ch.getAttribute('data-shading') || 'F8FAFC' }));
        });
      } else {
        xmlParts.push(serializeParagraphXml(ch, { isQuote: true, shadingColor: 'F8FAFC' }));
      }
    } else if (tag === 'ul' || tag === 'ol') {
      const items = ch.querySelectorAll(':scope > li');
      items.forEach((li) => {
        const innerP = li.querySelector(':scope > p');
        if (innerP) {
          xmlParts.push(serializeParagraphXml(innerP, { listType: tag }));
        } else {
          xmlParts.push(serializeParagraphXml(li, { listType: tag }));
        }
      });
    } else if (tag === 'hr') {
      xmlParts.push('<w:p><w:pPr><w:pBdr><w:bottom w:val="single" w:sz="6" w:space="1" w:color="CBD5E1"/></w:pBdr></w:pPr></w:p>');
    } else if (tag === 'table') {
      const rows = ch.querySelectorAll('tr');
      if (rows.length) {
        let tblXml = '<w:tbl><w:tblPr><w:tblW w:w="5000" w:type="pct"/><w:tblBorders><w:top w:val="single" w:sz="6" w:space="0" w:color="CBD5E1"/><w:left w:val="single" w:sz="6" w:space="0" w:color="CBD5E1"/><w:bottom w:val="single" w:sz="6" w:space="0" w:color="CBD5E1"/><w:right w:val="single" w:sz="6" w:space="0" w:color="CBD5E1"/><w:insideH w:val="single" w:sz="4" w:space="0" w:color="CBD5E1"/><w:insideV w:val="single" w:sz="4" w:space="0" w:color="CBD5E1"/></w:tblBorders></w:tblPr>';
        rows.forEach((tr) => {
          tblXml += '<w:tr>';
          tr.querySelectorAll(':scope > th, :scope > td').forEach((cell) => {
            const isTh = cell.tagName.toLowerCase() === 'th';
            const fillHex = normalizeColorToHex6(cell.getAttribute('data-bg') || cell.style?.backgroundColor) || (isTh ? 'F1F5F9' : null);
            const tcPrParts = ['<w:tcMar><w:top w:w="80" w:type="dxa"/><w:left w:w="110" w:type="dxa"/><w:bottom w:w="80" w:type="dxa"/><w:right w:w="110" w:type="dxa"/></w:tcMar>'];
            if (fillHex) {
              tcPrParts.push(`<w:shd w:val="clear" w:color="auto" w:fill="${fillHex}"/>`);
            }
            const cellBodyXml = serializeBlocksToWordXml(cell) || '<w:p/>';
            tblXml += `<w:tc><w:tcPr>${tcPrParts.join('')}</w:tcPr>${cellBodyXml}</w:tc>`;
          });
          tblXml += '</w:tr>';
        });
        tblXml += '</w:tbl><w:p/>';
        xmlParts.push(tblXml);
      }
    } else if (tag === 'pre') {
      xmlParts.push(serializeParagraphXml(ch, { shadingColor: 'F1F5F9' }));
    } else {
      xmlParts.push(serializeParagraphXml(ch));
    }
  }
  return xmlParts.join('');
}

/**
 * Ekspor HTML editor ke file Word OOXML (.docx) asli menggunakan JSZip,
 * mempertahankan warna huruf, highlight stabilo, blok paragraf, tabel, perataan, dan daftar.
 */
export async function exportHtmlToDocxBlob(title, htmlContent) {
  const parser = new DOMParser();
  const htmlDoc = parser.parseFromString(`<div>${htmlContent || '<p></p>'}</div>`, 'text/html');
  const root = htmlDoc.body.firstElementChild;

  const bodyXml = serializeBlocksToWordXml(root);
  const documentXml = `<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <w:body>
    ${bodyXml || '<w:p/>'}
    <w:sectPr>
      <w:pgSz w:w="11906" w:h="16838"/>
      <w:pgMar w:top="1134" w:right="1134" w:bottom="1134" w:left="1134" w:header="708" w:footer="708" w:gutter="0"/>
    </w:sectPr>
  </w:body>
</w:document>`;

  const contentTypesXml = `<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
  <Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>
  <Override PartName="/word/numbering.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.numbering+xml"/>
</Types>`;

  const rootRelsXml = `<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
</Relationships>`;

  const docRelsXml = `<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/numbering" Target="numbering.xml"/>
</Relationships>`;

  const stylesXml = `<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:docDefaults>
    <w:rPrDefault>
      <w:rPr>
        <w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:cs="Calibri"/>
        <w:sz w:val="22"/>
        <w:szCs w:val="22"/>
        <w:color w:val="1E293B"/>
      </w:rPr>
    </w:rPrDefault>
  </w:docDefaults>
  <w:style w:type="paragraph" w:default="1" w:styleId="Normal">
    <w:name w:val="Normal"/>
    <w:qFormat/>
  </w:style>
  <w:style w:type="paragraph" w:styleId="Heading1">
    <w:name w:val="heading 1"/>
    <w:basedOn w:val="Normal"/>
    <w:qFormat/>
    <w:rPr><w:b/><w:sz w:val="32"/><w:szCs w:val="32"/><w:color w:val="0F172A"/></w:rPr>
  </w:style>
  <w:style w:type="paragraph" w:styleId="Heading2">
    <w:name w:val="heading 2"/>
    <w:basedOn w:val="Normal"/>
    <w:qFormat/>
    <w:rPr><w:b/><w:sz w:val="27"/><w:szCs w:val="27"/><w:color w:val="1E293B"/></w:rPr>
  </w:style>
  <w:style w:type="paragraph" w:styleId="Heading3">
    <w:name w:val="heading 3"/>
    <w:basedOn w:val="Normal"/>
    <w:qFormat/>
    <w:rPr><w:b/><w:sz w:val="24"/><w:szCs w:val="24"/><w:color w:val="334155"/></w:rPr>
  </w:style>
  <w:style w:type="paragraph" w:styleId="Heading4">
    <w:name w:val="heading 4"/>
    <w:basedOn w:val="Normal"/>
    <w:qFormat/>
    <w:rPr><w:b/><w:sz w:val="22"/><w:szCs w:val="22"/><w:color w:val="334155"/></w:rPr>
  </w:style>
</w:styles>`;

  const numberingXml = `<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:abstractNum w:abstractNumId="1">
    <w:lvl w:ilvl="0">
      <w:start w:val="1"/>
      <w:numFmt w:val="bullet"/>
      <w:lvlText w:val="•"/>
      <w:lvlJc w:val="left"/>
      <w:pPr><w:ind w:left="720" w:hanging="360"/></w:pPr>
    </w:lvl>
  </w:abstractNum>
  <w:abstractNum w:abstractNumId="2">
    <w:lvl w:ilvl="0">
      <w:start w:val="1"/>
      <w:numFmt w:val="decimal"/>
      <w:lvlText w:val="%1."/>
      <w:lvlJc w:val="left"/>
      <w:pPr><w:ind w:left="720" w:hanging="360"/></w:pPr>
    </w:lvl>
  </w:abstractNum>
  <w:num w:numId="1"><w:abstractNumId w:val="1"/></w:num>
  <w:num w:numId="2"><w:abstractNumId w:val="2"/></w:num>
</w:numbering>`;

  const zip = new JSZip();
  zip.file('[Content_Types].xml', contentTypesXml);
  zip.folder('_rels').file('.rels', rootRelsXml);
  zip.folder('word').file('document.xml', documentXml);
  zip.folder('word').file('styles.xml', stylesXml);
  zip.folder('word').file('numbering.xml', numberingXml);
  zip.folder('word').folder('_rels').file('document.xml.rels', docRelsXml);

  return zip.generateAsync({
    type: 'blob',
    mimeType: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
  });
}
