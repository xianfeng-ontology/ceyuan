/* export-csv.js — 通用前端 CSV 导出（2026-08-17 · 零后端，策元执行工作台统一）
 * 用法：
 *   exportCSV(data, headers, filename)   data = [{col:val,...}]
 *   exportTableRows(rows, headers, fname) rows = DOM <tr> 数组
 */
(function () {
  function csvEsc(v) {
    var s = String(v == null ? '' : v);
    return /[",\n]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s;
  }
  window.exportCSV = function (data, headers, filename) {
    if (!data || !data.length) { toast('无数据可导出'); return; }
    var cols = headers.map(function (h) { return h.key; });
    var lines = [headers.map(function (h) { return csvEsc(h.label); }).join(',')];
    data.forEach(function (r) {
      lines.push(cols.map(function (k) { return csvEsc(r[k]); }).join(','));
    });
    download(lines.join('\r\n'), filename || 'export.csv');
  };
  window.exportTable = function (selector, filename) {
    var tb = document.querySelector(selector);
    if (!tb) { toast('未找到表格'); return; }
    var lines = [];
    tb.querySelectorAll('tr').forEach(function (tr) {
      var cells = [];
      tr.querySelectorAll('th,td').forEach(function (c) { cells.push(csvEsc(c.innerText.trim())); });
      if (cells.length) { lines.push(cells.join(',')); }
    });
    if (lines.length <= 1) { toast('无数据可导出'); return; }
    download(lines.join('\r\n'), filename || 'export.csv');
  };
  function download(content, fname) {
    var blob = new Blob(['\ufeff' + content], { type: 'text/csv;charset=utf-8' }); /* BOM 让 Excel 正确识别中文 */
    var a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = fname;
    document.body.appendChild(a);
    a.click();
    setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 300);
  }
})();
