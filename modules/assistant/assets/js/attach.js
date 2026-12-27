/* Photos and PDF for a question in a separate chat: paperclip, paste, drag and drop. assistant.js sends them with the message. */
(function () {
  'use strict';
  var clip = document.getElementById('assistant-chat-attach');
  if (!clip) return;
  var chat = document.getElementById('assistant-chat');
  var form = document.getElementById('assistant-chat-form');
  var input = document.getElementById('assistant-chat-input');
  var picker = document.getElementById('assistant-chat-files');
  var box = document.getElementById('assistant-chat-attached');
  var T = JSON.parse(clip.dataset.i18n);
  var max = +clip.dataset.max;
  var files = []; // {file, url, name, thumb}

  function draw() {
    box.replaceChildren.apply(box, files.map(function (f) {
      var item = document.createElement('span');
      if (f.thumb) {
        var img = document.createElement('img');
        img.src = f.thumb;
        img.alt = f.name;
        // A format this browser cannot show stays as its name.
        img.onerror = function () { img.replaceWith(f.name); };
        item.append(img);
      } else {
        item.append(f.name);
      }
      item.title = f.name;
      var x = document.createElement('button');
      x.type = 'button';
      x.textContent = '×';
      x.title = T.remove;
      x.setAttribute('aria-label', T.remove + ': ' + f.name);
      x.onclick = function () {
        files.splice(files.indexOf(f), 1);
        URL.revokeObjectURL(f.url);
        draw();
        input.focus();
      };
      item.append(x);
      return item;
    }));
    box.hidden = !files.length;
    input.required = !files.length;
  }
  function add(list) {
    list = Array.from(list);
    var good = list.filter(function (f) { return /^image\//.test(f.type) || f.type === 'application/pdf' || /\.pdf$/i.test(f.name); });
    if (good.length < list.length) alert(T.type);
    if (files.length + good.length > max) alert(T.many);
    good.slice(0, max - files.length).forEach(function (f) {
      var url = URL.createObjectURL(f);
      files.push({ file: f, url: url, name: f.name || 'image.png', thumb: /^image\//.test(f.type) ? url : '' });
    });
    draw();
  }

  clip.addEventListener('click', function () { picker.click(); });
  picker.addEventListener('change', function () { add(picker.files); picker.value = ''; input.focus(); });
  input.addEventListener('paste', function (ev) {
    var pasted = ev.clipboardData ? ev.clipboardData.files : [];
    // Tables copied from an office program carry a picture of themselves next to the text: the text is what is wanted.
    if (!pasted.length || ev.clipboardData.getData('text/plain')) return;
    ev.preventDefault();
    add(pasted);
  });

  var over = 0;
  var hasFiles = function (ev) { return ev.dataTransfer && Array.from(ev.dataTransfer.types).indexOf('Files') >= 0; };
  var lit = function (on) { chat.classList.toggle('is-dropping', on); };
  chat.addEventListener('dragenter', function (ev) { if (hasFiles(ev)) { over++; lit(true); } });
  chat.addEventListener('dragleave', function (ev) { if (hasFiles(ev) && --over <= 0) { over = 0; lit(false); } });
  chat.addEventListener('dragover', function (ev) { if (hasFiles(ev)) ev.preventDefault(); });
  chat.addEventListener('drop', function (ev) {
    if (!hasFiles(ev)) return;
    ev.preventDefault();
    over = 0;
    lit(false);
    add(ev.dataTransfer.files);
  });

  // For assistant.js: what is attached now; taking it empties the box, a refused question puts it back.
  chat.assistantFiles = function (take) {
    var out = files;
    if (take) {
      files = [];
      draw();
    }
    return out;
  };
  chat.assistantReturnFiles = function (list) {
    files = list.concat(files).slice(0, max);
    draw();
  };
  form.classList.add('has-attach');
})();
