/* Markdown of assistant answers: headings, lists, tables, quotes, code. */
(function () {
  'use strict';
  var linkify;
  var copyLabel = '';

  // ——— Markdown: the text is escaped first, only the tags below are ever produced ———
  function esc(s) {
    return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }
  /** Code spans are kept as they are, everything else goes through the caller's escaping linkifier. */
  function inline(s) {
    return s.split(/(`[^`]+`)/).map(function (part) {
      if (/^`[^`]+`$/.test(part)) return '<code>' + esc(part.slice(1, -1)) + '</code>';
      return linkify(part).replace(/(^|[\s(>])\*([^*\s][^*<]*)\*(?=$|[\s).,;:!?<])/g, '$1<i>$2</i>');
    }).join('');
  }
  var ITEM = /^(\s*)([-*+]|\d+[.)])\s+(.*)$/;
  function list(lines, i, indent) {
    var m = ITEM.exec(lines[i]);
    var ordered = /\d/.test(m[2]);
    var html = ordered ? '<ol start="' + parseInt(m[2], 10) + '">' : '<ul>';
    while (i < lines.length && (m = ITEM.exec(lines[i])) && m[1].length >= indent && /\d/.test(m[2]) === ordered) {
      html += '<li>' + inline(m[3]);
      i++;
      while (i < lines.length && lines[i].trim() !== '') {
        var sub = ITEM.exec(lines[i]);
        if (sub && sub[1].length > indent) {
          var r = list(lines, i, sub[1].length);
          html += r[0];
          i = r[1];
        } else if (!sub && /^\s{2,}/.test(lines[i])) {
          html += '<br>' + inline(lines[i].trim());
          i++;
        } else {
          break;
        }
      }
      html += '</li>';
      if (i + 1 < lines.length && lines[i].trim() === '' && ITEM.test(lines[i + 1])) i++;
    }
    return [html + (ordered ? '</ol>' : '</ul>'), i];
  }
  function cells(row) {
    return row.trim().replace(/^\||\|$/g, '').split('|').map(function (c) { return inline(c.trim()); });
  }
  function md(src) {
    var lines = src.replace(/\r/g, '').split('\n');
    var out = '';
    var i = 0;
    while (i < lines.length) {
      var l = lines[i];
      var m;
      if (l.trim() === '') { i++; continue; }
      if ((m = /^\s*(```|~~~)/.exec(l))) {
        var code = [];
        for (i++; i < lines.length && lines[i].trim().indexOf(m[1]) !== 0; i++) code.push(lines[i]);
        i++;
        out += '<div class="assistant-code"><button type="button" data-copy>' + esc(copyLabel) + '</button><pre><code>' + esc(code.join('\n')) + '</code></pre></div>';
      } else if ((m = /^(#{1,6})\s+(.*)$/.exec(l))) {
        var h = Math.min(4, m[1].length + 1);
        out += '<h' + h + '>' + inline(m[2]) + '</h' + h + '>';
        i++;
      } else if (/^\s*([-*_])(\s*\1){2,}\s*$/.test(l)) {
        out += '<hr>';
        i++;
      } else if (/^\s*>/.test(l)) {
        var q = [];
        for (; i < lines.length && /^\s*>/.test(lines[i]); i++) q.push(lines[i].replace(/^\s*>\s?/, ''));
        out += '<blockquote>' + md(q.join('\n')) + '</blockquote>';
      } else if (ITEM.test(l)) {
        var r = list(lines, i, ITEM.exec(l)[1].length);
        out += r[0];
        i = r[1];
      } else if (l.indexOf('|') >= 0 && /^\s*\|?\s*:?-+:?\s*(\|\s*:?-+:?\s*)*\|?\s*$/.test(lines[i + 1] || '')) {
        out += '<table><tr><th>' + cells(l).join('</th><th>') + '</th></tr>';
        for (i += 2; i < lines.length && lines[i].indexOf('|') >= 0; i++) out += '<tr><td>' + cells(lines[i]).join('</td><td>') + '</td></tr>';
        out += '</table>';
      } else {
        var p = [l];
        for (i++; i < lines.length && lines[i].trim() !== '' && !/^\s*(```|~~~|>|#{1,6}\s)/.test(lines[i]) && !ITEM.test(lines[i]); i++) p.push(lines[i]);
        out += '<p>' + p.map(inline).join('<br>') + '</p>';
      }
    }
    return out;
  }

  window.AssistantMarkdown = function (text, linkifier, copy) {
    linkify = linkifier;
    copyLabel = copy || 'Copy';
    return md(String(text));
  };
  /** One line without paragraphs, for cards.js. */
  window.AssistantMarkdown.inline = function (text, linkifier) {
    linkify = linkifier;
    return inline(String(text));
  };

  document.addEventListener('click', function (ev) {
    var b = ev.target.closest ? ev.target.closest('.assistant-code [data-copy]') : null;
    if (!b || !navigator.clipboard) return;
    navigator.clipboard.writeText(b.parentNode.querySelector('code').textContent).then(function () {
      var was = b.textContent;
      b.textContent = '✓';
      setTimeout(function () { b.textContent = was; }, 1500);
    });
  });
})();
