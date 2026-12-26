/* Voice question on /assistant: record, recognise through the asr queue, put the text into the message field. */
(function () {
  'use strict';
  var mic = document.getElementById('assistant-chat-mic');
  var chat = document.getElementById('assistant-chat');
  if (!mic || !chat) return;
  if (!navigator.mediaDevices || !window.MediaRecorder) { mic.hidden = true; return; }
  var T = JSON.parse(mic.dataset.i18n || '{}');
  var cancel = document.getElementById('assistant-chat-mic-cancel');
  var input = document.getElementById('assistant-chat-input');
  var hint = input.placeholder;
  var MAX_SEC = 300;
  var rec = null;
  var timer = 0;
  var answering = false;

  function state(name, text) {
    mic.dataset.state = name;
    mic.disabled = name === 'busy' || answering;
    // The message is sent only after the recording has turned into text.
    chat.assistantHold(name !== 'off');
    mic.title = name === 'on' ? T.stop : T.record;
    mic.setAttribute('aria-label', mic.title);
    cancel.hidden = name !== 'on';
    input.placeholder = text || hint;
  }
  function fail(message) {
    state('off');
    alert(message || T.failed);
  }
  function json(r) {
    return r.json().then(function (d) {
      if (!d.ok) throw new Error(d.error);
      return d;
    });
  }
  function wait(job, until) {
    return fetch('/assistant/voice?job=' + job, { headers: { Accept: 'application/json' } }).then(json).then(function (d) {
      if (d.state === 'done') {
        if (d.error) throw new Error(d.error);
        return d.text;
      }
      if (Date.now() > until) throw new Error(T.slow);
      return new Promise(function (ok) { setTimeout(ok, 1500); }).then(function () { return wait(job, until); });
    });
  }
  function send(blob) {
    state('busy', T.recognizing);
    var f = new FormData();
    f.append('audio', blob, 'voice');
    fetch('/assistant/voice', { method: 'POST', headers: { Accept: 'application/json' }, body: f }).then(json)
      .then(function (d) { return wait(d.job, Date.now() + 10 * 60000); })
      .then(function (text) {
        state('off');
        // Whatever was typed before the recording stays in front of it.
        var typed = input.value.trim();
        input.value = typed ? typed + '\n' + text : text;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.focus();
      })
      .catch(function (e) { fail(e.message); });
  }
  function start() {
    state('busy', T.allow_mic);
    navigator.mediaDevices.getUserMedia({ audio: true }).then(function (stream) {
      var parts = [];
      var began = Date.now();
      rec = new MediaRecorder(stream);
      rec.dropped = false;
      rec.ondataavailable = function (e) { if (e.data.size) parts.push(e.data); };
      rec.onstop = function () {
        clearInterval(timer);
        stream.getTracks().forEach(function (t) { t.stop(); });
        var r = rec;
        rec = null;
        if (r.dropped || !parts.length) { state('off'); return; }
        send(new Blob(parts, { type: r.mimeType || parts[0].type }));
      };
      rec.start();
      var tick = function () {
        var s = Math.floor((Date.now() - began) / 1000);
        state('on', T.recording + ' ' + Math.floor(s / 60) + ':' + ('0' + s % 60).slice(-2));
        if (s >= MAX_SEC) rec.stop();
      };
      tick();
      timer = setInterval(tick, 1000);
    }).catch(function () { fail(T.denied); });
  }

  mic.addEventListener('click', function () { if (rec) rec.stop(); else start(); });
  cancel.addEventListener('click', function () { if (rec) { rec.dropped = true; rec.stop(); } });
  chat.addEventListener('assistant:busy', function (ev) {
    answering = ev.detail;
    mic.disabled = answering || mic.dataset.state === 'busy';
  });
  state('off');
})();
