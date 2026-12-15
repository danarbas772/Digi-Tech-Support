import { Extension, Mark, Node, mergeAttributes } from '@tiptap/vue-3';

function buildStyleAttr(pairs) {
  const parts = [];
  Object.entries(pairs).forEach(([key, val]) => {
    if (val !== null && val !== undefined && String(val).trim() !== '') {
      parts.push(`${key}: ${val}`);
    }
  });
  return parts.length ? { style: parts.join('; ') } : {};
}

/**
 * Mark gaya huruf MS Word: Pewarnaan huruf (color), jenis huruf (fontFamily), ukuran huruf (fontSize).
 */
export const WordTextStyle = Mark.create({
  name: 'wordTextStyle',

  addAttributes() {
    return {
      color: {
        default: null,
        parseHTML: (el) => el.style?.color || el.getAttribute('color') || null,
        renderHTML: (attrs) => (attrs.color ? { style: `color: ${attrs.color}` } : {}),
      },
      fontFamily: {
        default: null,
        parseHTML: (el) => el.style?.fontFamily || el.getAttribute('face') || null,
        renderHTML: (attrs) => (attrs.fontFamily ? { style: `font-family: ${attrs.fontFamily}` } : {}),
      },
      fontSize: {
        default: null,
        parseHTML: (el) => el.style?.fontSize || null,
        renderHTML: (attrs) => (attrs.fontSize ? { style: `font-size: ${attrs.fontSize}` } : {}),
      },
    };
  },

  parseHTML() {
    return [
      {
        tag: 'span',
        getAttrs: (el) => {
          const has = el.style?.color || el.style?.fontFamily || el.style?.fontSize;
          return has ? {} : false;
        },
      },
      {
        tag: 'font',
        getAttrs: () => ({}),
      },
    ];
  },

  renderHTML({ HTMLAttributes }) {
    return ['span', mergeAttributes(HTMLAttributes), 0];
  },

  addCommands() {
    const updateAttr = (key, value) => ({ editor, chain }) => {
      const prev = editor.getAttributes('wordTextStyle') || {};
      const next = { ...prev, [key]: value || null };
      const hasAny = Boolean(next.color || next.fontFamily || next.fontSize);
      if (!hasAny) {
        return chain().focus().unsetMark(this.name).run();
      }
      return chain().focus().setMark(this.name, next).run();
    };

    return {
      setWordColor: (color) => updateAttr('color', color),
      unsetWordColor: () => updateAttr('color', null),
      setWordFontFamily: (fontFamily) => updateAttr('fontFamily', fontFamily),
      unsetWordFontFamily: () => updateAttr('fontFamily', null),
      setWordFontSize: (fontSize) => updateAttr('fontSize', fontSize),
      unsetWordFontSize: () => updateAttr('fontSize', null),
    };
  },
});

/**
 * Mark Block Text / Stabilo (Text Highlight Color ala Microsoft Word).
 */
export const WordHighlight = Mark.create({
  name: 'wordHighlight',

  addAttributes() {
    return {
      color: {
        default: '#fef08a',
        parseHTML: (el) => el.getAttribute('data-color') || el.style?.backgroundColor || '#fef08a',
        renderHTML: (attrs) => {
          if (!attrs.color) return {};
          return {
            'data-color': attrs.color,
            style: `background-color: ${attrs.color}; padding: 0 2px; border-radius: 3px;`,
          };
        },
      },
    };
  },

  parseHTML() {
    return [
      { tag: 'mark' },
      {
        tag: 'span',
        getAttrs: (el) => {
          const bg = el.style?.backgroundColor;
          if (!bg || bg === 'transparent' || bg === 'inherit') return false;
          return { color: bg };
        },
      },
    ];
  },

  renderHTML({ HTMLAttributes }) {
    return ['mark', mergeAttributes(HTMLAttributes), 0];
  },

  addCommands() {
    return {
      setWordHighlight: (color = '#fef08a') => ({ commands }) => {
        if (!color) return commands.unsetMark(this.name);
        return commands.setMark(this.name, { color });
      },
      toggleWordHighlight: (color = '#fef08a') => ({ commands }) => {
        return commands.toggleMark(this.name, { color });
      },
      unsetWordHighlight: () => ({ commands }) => commands.unsetMark(this.name),
    };
  },
});

/**
 * Mark Subscript (x₂) & Superscript (x²) ala Microsoft Word.
 */
export const WordSubscript = Mark.create({
  name: 'wordSubscript',
  excludes: 'wordSuperscript',
  parseHTML() {
    return [{ tag: 'sub' }];
  },
  renderHTML({ HTMLAttributes }) {
    return ['sub', mergeAttributes(HTMLAttributes), 0];
  },
  addCommands() {
    return {
      toggleWordSubscript: () => ({ commands }) => commands.toggleMark(this.name),
    };
  },
});

export const WordSuperscript = Mark.create({
  name: 'wordSuperscript',
  excludes: 'wordSubscript',
  parseHTML() {
    return [{ tag: 'sup' }];
  },
  renderHTML({ HTMLAttributes }) {
    return ['sup', mergeAttributes(HTMLAttributes), 0];
  },
  addCommands() {
    return {
      toggleWordSuperscript: () => ({ commands }) => commands.toggleMark(this.name),
    };
  },
});

/**
 * Global Paragraph Attributes ala MS Word: Perataan (Align), Indentasi, Spasi Baris, Shading Blok Paragraf.
 */
export const WordParagraphAttrs = Extension.create({
  name: 'wordParagraphAttrs',

  addGlobalAttributes() {
    return [
      {
        types: ['heading', 'paragraph', 'blockquote'],
        attributes: {
          textAlign: {
            default: 'left',
            parseHTML: (el) => el.style?.textAlign || 'left',
            renderHTML: (attrs) => (
              attrs.textAlign && attrs.textAlign !== 'left'
                ? { style: `text-align: ${attrs.textAlign}` }
                : {}
            ),
          },
          indent: {
            default: 0,
            parseHTML: (el) => {
              const raw = el.getAttribute('data-indent');
              if (raw && !Number.isNaN(Number(raw))) return Number(raw);
              const ml = el.style?.marginLeft;
              if (ml && ml.endsWith('rem')) return Math.round(parseFloat(ml) / 1.5) || 0;
              return 0;
            },
            renderHTML: (attrs) => (
              attrs.indent > 0
                ? { 'data-indent': String(attrs.indent), style: `margin-left: ${attrs.indent * 1.5}rem` }
                : {}
            ),
          },
          lineHeight: {
            default: null,
            parseHTML: (el) => el.style?.lineHeight || null,
            renderHTML: (attrs) => (
              attrs.lineHeight ? { style: `line-height: ${attrs.lineHeight}` } : {}
            ),
          },
          shadingColor: {
            default: null,
            parseHTML: (el) => el.getAttribute('data-shading') || el.style?.backgroundColor || null,
            renderHTML: (attrs) => (
              attrs.shadingColor
                ? {
                    'data-shading': attrs.shadingColor,
                    ...buildStyleAttr({
                      'background-color': attrs.shadingColor,
                      padding: '6px 10px',
                      'border-radius': '6px',
                    }),
                  }
                : {}
            ),
          },
        },
      },
    ];
  },

  addCommands() {
    const applyAttrToSelectedBlocks = (key, value) => ({ state, dispatch }) => {
      const { from, to } = state.selection;
      const tr = state.tr;
      const targetTypes = new Set(['heading', 'paragraph', 'blockquote']);
      let updated = false;

      state.doc.nodesBetween(from, to, (node, pos) => {
        if (targetTypes.has(node.type.name)) {
          const val = typeof value === 'function' ? value(node) : value;
          tr.setNodeMarkup(pos, undefined, { ...node.attrs, [key]: val });
          updated = true;
        }
      });

      if (updated && dispatch) {
        dispatch(tr);
      }
      return updated;
    };

    return {
      setWordTextAlign: (alignment) => applyAttrToSelectedBlocks('textAlign', alignment || 'left'),
      increaseWordIndent: () => applyAttrToSelectedBlocks('indent', (node) => Math.min(6, (Number(node.attrs.indent) || 0) + 1)),
      decreaseWordIndent: () => applyAttrToSelectedBlocks('indent', (node) => Math.max(0, (Number(node.attrs.indent) || 0) - 1)),
      setWordLineHeight: (lh) => applyAttrToSelectedBlocks('lineHeight', lh || null),
      setWordParagraphShading: (color) => applyAttrToSelectedBlocks('shadingColor', color || null),
      clearWordAllFormatting: () => ({ chain, state, dispatch }) => {
        chain().focus().unsetAllMarks().run();
        const { from, to } = state.selection;
        const tr = state.tr;
        const targetTypes = new Set(['heading', 'paragraph', 'blockquote']);
        state.doc.nodesBetween(from, to, (node, pos) => {
          if (targetTypes.has(node.type.name)) {
            tr.setNodeMarkup(pos, undefined, {
              ...node.attrs,
              textAlign: 'left',
              indent: 0,
              lineHeight: null,
              shadingColor: null,
            });
          }
        });
        if (dispatch) dispatch(tr);
        return true;
      },
    };
  },
});

function findTableAncestor(state) {
  const { $from } = state.selection;
  let tableInfo = null;
  let rowInfo = null;
  let cellInfo = null;
  for (let d = $from.depth; d > 0; d--) {
    const node = $from.node(d);
    if (!cellInfo && (node.type.name === 'wordTableCell' || node.type.name === 'wordTableHeader')) {
      cellInfo = { node, depth: d, pos: $from.before(d), index: $from.index(d - 1) };
    } else if (!rowInfo && node.type.name === 'wordTableRow') {
      rowInfo = { node, depth: d, pos: $from.before(d), index: $from.index(d - 1) };
    } else if (!tableInfo && node.type.name === 'wordTable') {
      tableInfo = { node, depth: d, pos: $from.before(d) };
      break;
    }
  }
  return { tableInfo, rowInfo, cellInfo };
}

/**
 * Node Tabel Word sederhana & penuh (<table>, <tr>, <th>, <td>) beserta aksi tambah/hapus baris & kolom.
 */
export const WordTable = Node.create({
  name: 'wordTable',
  group: 'block',
  content: 'wordTableRow+',
  isolating: true,

  parseHTML() {
    return [{ tag: 'table' }];
  },

  renderHTML({ HTMLAttributes }) {
    return ['table', mergeAttributes(HTMLAttributes), ['tbody', 0]];
  },

  addCommands() {
    return {
      insertWordTable: ({ rows = 3, cols = 3 } = {}) => ({ state, dispatch }) => {
        const { schema } = state;
        const rowNodes = [];
        for (let r = 0; r < rows; r++) {
          const cellNodes = [];
          const cellType = r === 0 ? schema.nodes.wordTableHeader : schema.nodes.wordTableCell;
          for (let c = 0; c < cols; c++) {
            const text = r === 0 ? `Header ${c + 1}` : ' ';
            const p = schema.nodes.paragraph.create(null, text.trim() ? schema.text(text) : undefined);
            cellNodes.push(cellType.create(null, [p]));
          }
          rowNodes.push(schema.nodes.wordTableRow.create(null, cellNodes));
        }
        const tableNode = schema.nodes.wordTable.create(null, rowNodes);
        if (dispatch) {
          const tr = state.tr.replaceSelectionWith(tableNode).scrollIntoView();
          dispatch(tr);
        }
        return true;
      },

      addWordRowAfter: () => ({ state, dispatch }) => {
        const { tableInfo, rowInfo } = findTableAncestor(state);
        if (!tableInfo || !rowInfo) return false;
        const colsCount = rowInfo.node.childCount || 1;
        const { schema } = state;
        const cells = [];
        for (let i = 0; i < colsCount; i++) {
          cells.push(schema.nodes.wordTableCell.create(null, [schema.nodes.paragraph.create()]));
        }
        const newRow = schema.nodes.wordTableRow.create(null, cells);
        const insertPos = rowInfo.pos + rowInfo.node.nodeSize;
        if (dispatch) {
          dispatch(state.tr.insert(insertPos, newRow));
        }
        return true;
      },

      deleteWordRow: () => ({ state, dispatch }) => {
        const { tableInfo, rowInfo } = findTableAncestor(state);
        if (!tableInfo || !rowInfo) return false;
        if (tableInfo.node.childCount <= 1) {
          if (dispatch) {
            dispatch(state.tr.delete(tableInfo.pos, tableInfo.pos + tableInfo.node.nodeSize));
          }
          return true;
        }
        if (dispatch) {
          dispatch(state.tr.delete(rowInfo.pos, rowInfo.pos + rowInfo.node.nodeSize));
        }
        return true;
      },

      addWordColAfter: () => ({ state, dispatch }) => {
        const { tableInfo, cellInfo } = findTableAncestor(state);
        if (!tableInfo || !cellInfo) return false;
        const { schema } = state;
        const colIdx = cellInfo.index;
        const newRows = [];
        for (let r = 0; r < tableInfo.node.childCount; r++) {
          const row = tableInfo.node.child(r);
          const cells = [];
          for (let c = 0; c < row.childCount; c++) {
            cells.push(row.child(c));
            if (c === colIdx) {
              const type = r === 0 && row.child(c).type.name === 'wordTableHeader'
                ? schema.nodes.wordTableHeader
                : schema.nodes.wordTableCell;
              cells.push(type.create(null, [schema.nodes.paragraph.create()]));
            }
          }
          newRows.push(schema.nodes.wordTableRow.create(row.attrs, cells));
        }
        const updatedTable = schema.nodes.wordTable.create(tableInfo.node.attrs, newRows);
        if (dispatch) {
          dispatch(state.tr.replaceWith(tableInfo.pos, tableInfo.pos + tableInfo.node.nodeSize, updatedTable));
        }
        return true;
      },

      deleteWordCol: () => ({ state, dispatch }) => {
        const { tableInfo, rowInfo, cellInfo } = findTableAncestor(state);
        if (!tableInfo || !rowInfo || !cellInfo) return false;
        if (rowInfo.node.childCount <= 1) {
          if (dispatch) {
            dispatch(state.tr.delete(tableInfo.pos, tableInfo.pos + tableInfo.node.nodeSize));
          }
          return true;
        }
        const { schema } = state;
        const colIdx = cellInfo.index;
        const newRows = [];
        for (let r = 0; r < tableInfo.node.childCount; r++) {
          const row = tableInfo.node.child(r);
          const cells = [];
          for (let c = 0; c < row.childCount; c++) {
            if (c !== colIdx) cells.push(row.child(c));
          }
          newRows.push(schema.nodes.wordTableRow.create(row.attrs, cells));
        }
        const updatedTable = schema.nodes.wordTable.create(tableInfo.node.attrs, newRows);
        if (dispatch) {
          dispatch(state.tr.replaceWith(tableInfo.pos, tableInfo.pos + tableInfo.node.nodeSize, updatedTable));
        }
        return true;
      },

      setWordCellBackground: (color) => ({ state, dispatch }) => {
        const { cellInfo } = findTableAncestor(state);
        if (!cellInfo) return false;
        if (dispatch) {
          dispatch(state.tr.setNodeMarkup(cellInfo.pos, undefined, {
            ...cellInfo.node.attrs,
            backgroundColor: color || null,
          }));
        }
        return true;
      },

      deleteWordTable: () => ({ state, dispatch }) => {
        const { tableInfo } = findTableAncestor(state);
        if (!tableInfo) return false;
        if (dispatch) {
          dispatch(state.tr.delete(tableInfo.pos, tableInfo.pos + tableInfo.node.nodeSize));
        }
        return true;
      },
    };
  },
});

export const WordTableRow = Node.create({
  name: 'wordTableRow',
  content: '(wordTableCell | wordTableHeader)+',
  parseHTML() {
    return [{ tag: 'tr' }];
  },
  renderHTML({ HTMLAttributes }) {
    return ['tr', mergeAttributes(HTMLAttributes), 0];
  },
});

function createCellAttrs() {
  return {
    backgroundColor: {
      default: null,
      parseHTML: (el) => el.getAttribute('data-bg') || el.style?.backgroundColor || null,
      renderHTML: (attrs) => (
        attrs.backgroundColor
          ? { 'data-bg': attrs.backgroundColor, style: `background-color: ${attrs.backgroundColor}` }
          : {}
      ),
    },
    colspan: {
      default: 1,
      parseHTML: (el) => Number(el.getAttribute('colspan')) || 1,
      renderHTML: (attrs) => (attrs.colspan > 1 ? { colspan: String(attrs.colspan) } : {}),
    },
    rowspan: {
      default: 1,
      parseHTML: (el) => Number(el.getAttribute('rowspan')) || 1,
      renderHTML: (attrs) => (attrs.rowspan > 1 ? { rowspan: String(attrs.rowspan) } : {}),
    },
  };
}

export const WordTableHeader = Node.create({
  name: 'wordTableHeader',
  content: 'block+',
  isolating: true,
  addAttributes: createCellAttrs,
  parseHTML() {
    return [{ tag: 'th' }];
  },
  renderHTML({ HTMLAttributes }) {
    return ['th', mergeAttributes(HTMLAttributes), 0];
  },
});

export const WordTableCell = Node.create({
  name: 'wordTableCell',
  content: 'block+',
  isolating: true,
  addAttributes: createCellAttrs,
  parseHTML() {
    return [{ tag: 'td' }];
  },
  renderHTML({ HTMLAttributes }) {
    return ['td', mergeAttributes(HTMLAttributes), 0];
  },
});
