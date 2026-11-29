/* QR Code Finder — interaksi kecil (tanpa library) */
(function () {
  'use strict';

  function toast(msg) {
    var t = document.createElement('div');
    t.className = 'toast';
    t.textContent = msg;
    document.body.appendChild(t);
    setTimeout(function () { t.remove(); }, 1700);
  }

  // Salin isi QR
  document.addEventListener('click', function (ev) {
    var btn = ev.target.closest('[data-copy]');
    if (!btn) return;
    var text = btn.getAttribute('data-copy');
    var done = function () { toast('Disalin ke clipboard'); };
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(done);
    } else {
      var ta = document.createElement('textarea');
      ta.value = text;
      ta.style.position = 'fixed';
      ta.style.opacity = '0';
      document.body.appendChild(ta);
      ta.select();
      try { document.execCommand('copy'); done(); } catch (e) { /* abaikan */ }
      ta.remove();
    }
  });

  // Lompat ke detik tertentu di pemutar YouTube tersemat
  document.addEventListener('click', function (ev) {
    var btn = ev.target.closest('[data-seek]');
    if (!btn) return;
    var player = document.getElementById('yt-player');
    var t = parseInt(btn.getAttribute('data-seek'), 10) || 0;
    if (!player) return;
    var send = function (func, args) {
      player.contentWindow.postMessage(JSON.stringify({ event: 'command', func: func, args: args || [] }), '*');
    };
    send('seekTo', [t, true]);
    send('playVideo');
    player.scrollIntoView({ behavior: 'smooth', block: 'center' });
  });

  // Konfirmasi sebelum hapus
  document.addEventListener('submit', function (ev) {
    var msg = ev.target.getAttribute('data-confirm');
    if (msg && !window.confirm(msg)) ev.preventDefault();
  });

  // Tombol pindai: cegah klik ganda
  var form = document.getElementById('scan-form');
  if (form) {
    form.addEventListener('submit', function () {
      var b = document.getElementById('scan-btn');
      b.disabled = true;
      b.lastChild.textContent = ' Memulai…';
    });
  }

  // Halaman progres: polling status setiap detik
  var page = document.getElementById('progress');
  if (page && ['running', 'queued'].indexOf(page.dataset.state) !== -1) {
    var id = page.dataset.id;
    var $ = function (s) { return document.getElementById(s); };
    var stepKeys = Array.prototype.map.call(document.querySelectorAll('#p-steps li'), function (li) { return li.dataset.step; });
    var failures = 0;

    var render = function (st) {
      var pct = Math.max(0, Math.min(100, st.progress || 0));
      $('p-bar').style.width = pct + '%';
      $('p-percent').textContent = Math.round(pct) + '%';
      if (st.message) $('p-message').textContent = st.message;
      if (st.video) {
        $('p-title').textContent = st.video.title;
        $('p-channel').textContent = st.video.channel || '';
        document.title = st.video.title + ' · QR Code Finder';
      }
      var cur = stepKeys.indexOf(st.step || 'meta');
      document.querySelectorAll('#p-steps li').forEach(function (li, i) {
        li.className = i < cur || st.state === 'done' ? 'done'
          : i === cur ? (st.state === 'error' ? 'failed' : (st.state === 'cancelled' ? '' : 'active')) : '';
      });
      if (typeof st.log === 'string') {
        var log = $('p-log');
        var atBottom = log.scrollTop + log.clientHeight >= log.scrollHeight - 10;
        log.textContent = st.log;
        if (atBottom) log.scrollTop = log.scrollHeight;
      }
      if (st.state === 'error') {
        $('p-error').hidden = false;
        $('p-error-text').textContent = st.error || 'Terjadi kesalahan.';
      }
      if (st.state === 'cancelled') $('p-cancelled').hidden = false;
      var finished = ['done', 'error', 'cancelled'].indexOf(st.state) !== -1;
      $('p-cancel-form').hidden = finished;
      $('p-retry').hidden = !(st.state === 'error' || st.state === 'cancelled');
      $('p-delete-form').hidden = !(st.state === 'error' || st.state === 'cancelled');
      return finished;
    };

    var poll = function () {
      fetch('api.php?action=status&id=' + encodeURIComponent(id), { cache: 'no-store' })
        .then(function (r) { return r.json(); })
        .then(function (st) {
          failures = 0;
          if (render(st)) {
            if (st.state === 'done') setTimeout(function () { location.reload(); }, 600);
            return;
          }
          setTimeout(poll, 1000);
        })
        .catch(function () {
          failures++;
          setTimeout(poll, Math.min(10000, 1000 * failures));
        });
    };
    poll();
  }

  // Tombol "Pasang otomatis": cegah klik ganda
  document.addEventListener('submit', function (ev) {
    if (ev.defaultPrevented || !/action=start/.test(ev.target.getAttribute('action') || '')) return;
    var b = ev.target.querySelector('button[type=submit]');
    if (b) { b.disabled = true; b.textContent = 'Memulai…'; }
  });

  // Halaman pemasangan: polling status setiap detik
  var inst = document.getElementById('install');
  if (inst && ['running', 'queued'].indexOf(inst.dataset.state) !== -1) {
    var fmtMB = function (b) { return (b / 1048576).toLocaleString('id-ID', { maximumFractionDigits: 1 }) + ' MB'; };
    var stateText = function (i) {
      switch (i.state) {
        case 'skip': return 'Sudah ada';
        case 'pending': return 'Menunggu';
        case 'download': return i.total > 0 ? 'Mengunduh ' + Math.floor(i.bytes / i.total * 100) + '%' : (i.bytes ? 'Mengunduh… ' + fmtMB(i.bytes) : 'Menghubungkan…');
        case 'extract': return 'Mengekstrak…';
        case 'done': return 'Terpasang';
        case 'error': return 'Gagal';
      }
      return '';
    };
    var instFailures = 0;
    var instPoll = function () {
      fetch('install.php?action=status', { cache: 'no-store' })
        .then(function (r) { return r.json(); })
        .then(function (st) {
          instFailures = 0;
          var pct = Math.max(0, Math.min(100, st.progress || 0));
          document.getElementById('i-bar').style.width = pct + '%';
          document.getElementById('i-percent').textContent = Math.round(pct) + '%';
          if (st.message) document.getElementById('i-message').textContent = st.message;
          Object.keys(st.items || {}).forEach(function (key) {
            var li = inst.querySelector('[data-key="' + key + '"]');
            if (!li) return;
            li.className = 'inst-item is-' + st.items[key].state;
            li.querySelector('.inst-state').textContent = stateText(st.items[key]);
          });
          var log = document.getElementById('i-log');
          if (log && typeof st.log === 'string') log.textContent = st.log;
          if (['running', 'queued'].indexOf(st.state) === -1) {
            setTimeout(function () { location.href = 'install.php'; }, 700);
            return;
          }
          setTimeout(instPoll, 1000);
        })
        .catch(function () {
          instFailures++;
          setTimeout(instPoll, Math.min(10000, 1000 * instFailures));
        });
    };
    instPoll();
  }
})();
