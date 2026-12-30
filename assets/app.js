/* JavaScript secukupnya: modal, filter tabel instan, jam, dan grafik (canvas, tanpa library). */
(function () {
  'use strict';

  window.rupiah = function (n) {
    return 'Rp ' + Number(n || 0).toLocaleString('id-ID', { maximumFractionDigits: 0 });
  };

  window.formatRibuan = function (v, keepLeadingZeros) {
    var d = String(v === null || v === undefined ? '' : v).replace(/\D/g, '');
    if (!d) { return ''; }
    if (!keepLeadingZeros) { d = d.replace(/^0+(?=\d)/, ''); }
    return d.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
  };

  window.parseRibuan = function (v) {
    var d = String(v === null || v === undefined ? '' : v).replace(/\D/g, '');
    return d ? parseInt(d, 10) : 0;
  };

  document.addEventListener('input', function (e) {
    var el = e.target.closest('[data-rupiah-input]');
    if (!el) { return; }
    var raw = el.value;
    var pos = el.selectionStart === null ? raw.length : el.selectionStart;
    var digitsLeft = raw.slice(0, pos).replace(/\D/g, '').length;
    var formatted = window.formatRibuan(raw, true);
    var newPos = 0, seen = 0;
    while (newPos < formatted.length && seen < digitsLeft) {
      if (/\d/.test(formatted.charAt(newPos))) { seen++; }
      newPos++;
    }
    el.value = formatted;
    if (typeof el.setSelectionRange === 'function') { el.setSelectionRange(newPos, newPos); }
  });

  document.addEventListener('blur', function (e) {
    var el = e.target.closest('[data-rupiah-input]');
    if (!el) { return; }
    el.value = window.formatRibuan(el.value);
  }, true);

  // Konfirmasi untuk tombol/link ber-atribut data-confirm.
  document.addEventListener('click', function (e) {
    var c = e.target.closest('[data-confirm]');
    if (c && !confirm(c.dataset.confirm)) { e.preventDefault(); e.stopPropagation(); }
  }, true);

  // Modal <dialog>: data-open="id-dialog" (+ data-values JSON untuk mengisi form), data-close menutup.
  document.addEventListener('click', function (e) {
    var o = e.target.closest('[data-open]');
    if (o) {
      var d = document.getElementById(o.dataset.open);
      if (o.dataset.values) { fillForm(d, JSON.parse(o.dataset.values)); }
      d.showModal();
      return;
    }
    var x = e.target.closest('[data-close]');
    if (x) { x.closest('dialog').close(); }
  });

  function fillForm(root, values) {
    Object.keys(values).forEach(function (k) {
      var el = root.querySelector('[name="' + k + '"]');
      if (el && el.type !== 'file') {
        var val = values[k] === null ? '' : values[k];
        el.value = el.hasAttribute('data-rupiah-input') ? window.formatRibuan(val) : val;
      }
    });
    var fileEl = root.querySelector('input[type="file"]');
    if (fileEl) { fileEl.value = ''; }
    var preview = root.querySelector('[data-photo-preview]');
    if (preview) {
      var wrap = preview.parentElement;
      if (values.photo_url) {
        preview.src = values.photo_url;
        wrap.hidden = false;
      } else {
        preview.removeAttribute('src');
        wrap.hidden = true;
      }
    }
  }

  /**
   * Filter tabel/daftar instan (sejak 1 huruf diketik).
   * rowsSelector: elemen yang difilter, masing-masing punya data-<attr>.
   * controls: [{el, attr, type:'text'|'select'|'range'|'from'|'to'}]  (nilai kosong = semua)
   */
  window.bindFilter = function (rowsSelector, controls) {
    var rows = [].slice.call(document.querySelectorAll(rowsSelector));
    function apply() {
      var tables = [];
      rows.forEach(function (r) {
        var ok = true;
        controls.forEach(function (c) {
          var v = c.el.value.trim().toLowerCase();
          if (!v) { return; }
          var a = (r.dataset[c.attr] || '').toLowerCase();
          if (c.type === 'text') { if (a.indexOf(v) === -1) { ok = false; } }
          else if (c.type === 'range') {                               // satu kalender, 2 klik (awal & akhir)
            var f = c.el.dataset.from || '', t = c.el.dataset.to || '';
            if ((f && a < f) || (t && a > t)) { ok = false; }
          }
          else if (c.type === 'from') { if (a < v) { ok = false; } }   // tanggal awal (YYYY-MM-DD)
          else if (c.type === 'to') { if (a > v) { ok = false; } }     // tanggal akhir
          else if (a !== v) { ok = false; }
        });
        r.dataset.filteredOut = ok ? '0' : '1';
        r.hidden = !ok;
        var tbl = r.closest('table');
        if (tbl && tables.indexOf(tbl) === -1) { tables.push(tbl); }
      });
      tables.forEach(function (tbl) {
        if (typeof tbl._repaginate === 'function') { tbl._repaginate(true); }
      });
    }
    controls.forEach(function (c) { c.el.addEventListener(c.type === 'text' ? 'input' : 'change', apply); });
    apply();
  };

  /** Paginasi tabel per N baris (default 10), format kompak: <= 1 2 ... 25 26 => */
  window.paginateTable = function (tableSelector, perPage) {
    var tbl = document.querySelector(tableSelector);
    if (!tbl || !tbl.tBodies.length) { return; }
    perPage = perPage || 10;
    var page = 1, fullBodyH = 0;
    var nav = document.createElement('div');
    nav.className = 'pagination';
    nav.hidden = true;
    var anchor = tbl.parentElement && tbl.parentElement.classList.contains('table-scroll') ? tbl.parentElement : tbl;
    anchor.parentNode.insertBefore(nav, anchor.nextSibling);

    function pageTokens(cur, total) {
      if (total <= 6) {
        var all = [];
        for (var i = 1; i <= total; i++) { all.push(i); }
        return all;
      }
      if (cur <= 2) { return [1, 2, '...', total - 1, total]; }
      if (cur >= total - 1) { return [1, 2, '...', total - 1, total]; }
      return [1, '...', cur - 1, cur, cur + 1, '...', total];
    }

    function render(resetPage) {
      if (resetPage) { page = 1; }
      var tbody = tbl.tBodies[0];
      var oldSpacer = tbody.querySelector('tr.page-spacer');
      if (oldSpacer) { oldSpacer.remove(); }

      var allRows = [].slice.call(tbody.rows);
      var visible = allRows.filter(function (r) { return r.dataset.filteredOut !== '1'; });
      var totalPages = Math.max(1, Math.ceil(visible.length / perPage));
      if (page > totalPages) { page = totalPages; }
      var start = (page - 1) * perPage, end = start + perPage;

      allRows.forEach(function (r) { r.hidden = true; });
      var shownCount = 0;
      visible.forEach(function (r, idx) {
        var hide = idx < start || idx >= end;
        r.hidden = hide;
        if (!hide) { shownCount++; }
      });

      if (visible.length > perPage) {
        if (page === 1 && shownCount === perPage && tbody.offsetParent !== null) {
          fullBodyH = tbody.getBoundingClientRect().height;
        } else if (shownCount < perPage && fullBodyH > 0) {
          var diff = Math.round(fullBodyH - tbody.getBoundingClientRect().height);
          if (diff > 0) {
            var sp = document.createElement('tr');
            sp.className = 'page-spacer';
            var td = document.createElement('td');
            td.colSpan = tbl.tHead && tbl.tHead.rows[0] ? tbl.tHead.rows[0].cells.length : 1;
            td.style.height = diff + 'px';
            sp.appendChild(td);
            tbody.appendChild(sp);
          }
        }
      }

      nav.innerHTML = '';
      if (visible.length <= perPage) { nav.hidden = true; return; }
      nav.hidden = false;

      function mkBtn(label, target, disabled, active, aria) {
        var b = document.createElement('button');
        b.type = 'button';
        if (label.indexOf('<svg') === 0) { b.innerHTML = label; } else { b.textContent = label; }
        if (aria) { b.setAttribute('aria-label', aria); }
        if (active) { b.className = 'is-active'; }
        b.disabled = !!disabled;
        if (!disabled && !active) {
          b.addEventListener('click', function () { page = target; render(false); });
        }
        return b;
      }

      var prevIcon = '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 3.5L5.5 8 10 12.5"/></svg>';
      var nextIcon = '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 3.5L10.5 8 6 12.5"/></svg>';
      nav.appendChild(mkBtn(prevIcon, page - 1, page <= 1, false, 'Halaman sebelumnya'));
      pageTokens(page, totalPages).forEach(function (tok) {
        if (tok === '...') {
          var s = document.createElement('span');
          s.className = 'dots';
          s.textContent = '....';
          nav.appendChild(s);
        } else {
          nav.appendChild(mkBtn(String(tok), tok, false, tok === page));
        }
      });
      nav.appendChild(mkBtn(nextIcon, page + 1, page >= totalPages, false, 'Halaman berikutnya'));
    }

    tbl._repaginate = render;
    render(true);
  };


  /**
   * Kalender rentang tanggal (satu kalender): klik tanggal awal, lalu klik tanggal akhir.
   * Hasil: input.value = 'YYYY-MM-DD s/d YYYY-MM-DD', input.dataset.from / .to; event 'change' dikirim.
   * Klik tanggal yang sama dua kali = satu hari. Tombol "Hapus filter" mengosongkan.
   */
  window.rangePicker = function (input) {
    var MONTHS = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    var MONTHS_SHORT = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agt', 'Sep', 'Okt', 'Nov', 'Des'];
    var DAYS = ['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'];
    var start = input.dataset.from || null, end = input.dataset.to || null, today = new Date(), view = new Date(today.getFullYear(), today.getMonth(), 1);
    var mode = 'day', yearBase = Math.floor(view.getFullYear() / 12) * 12;
    var panel = document.createElement('div');
    panel.className = 'datepanel';
    panel.hidden = true;
    input.readOnly = true;
    input.classList.add('date-btn');
    var wrap = document.createElement('span');
    wrap.className = 'datewrap';
    input.parentNode.insertBefore(wrap, input);
    wrap.appendChild(input);
    wrap.appendChild(panel);

    function pad(n) { return (n < 10 ? '0' : '') + n; }
    function fmt(y, m, d) { return y + '-' + pad(m + 1) + '-' + pad(d); }
    function btn(text, onclick, cls) {
      var b = document.createElement('button');
      b.type = 'button';
      b.textContent = text;
      if (cls) { b.className = cls; }
      b.addEventListener('click', function (e) {
        e.stopPropagation();
        onclick(e);
      });
      return b;
    }

    function apply() {
      input.dataset.from = start || '';
      input.dataset.to = end || '';
      input.value = start && end ? start + ' s/d ' + end : '';
      input.dispatchEvent(new Event('change'));
    }

    function pick(d) {
      if (!start || end) { start = d; end = null; render(); return; }   // klik pertama
      if (d < start) { end = start; start = d; } else { end = d; }      // klik kedua
      apply();
      panel.hidden = true;
    }

    function render() {
      panel.innerHTML = '';
      var y = view.getFullYear(), m = view.getMonth();
      var head = document.createElement('div');
      head.className = 'datepanel-head';

      head.appendChild(btn('<', function () {
        if (mode === 'year') { yearBase -= 12; }
        else if (mode === 'month') { view = new Date(y - 1, m, 1); }
        else { view = new Date(y, m - 1, 1); }
        render();
      }));

      var titleWrap = document.createElement('span');
      titleWrap.className = 'datepanel-title';
      titleWrap.appendChild(btn(MONTHS[m] + ' ▾', function () {
        mode = mode === 'month' ? 'day' : 'month';
        render();
      }, 'datepanel-pickbtn' + (mode === 'month' ? ' is-open' : '')));
      var yrLabel = mode === 'year' ? (yearBase + '–' + (yearBase + 11)) : String(y);
      titleWrap.appendChild(btn(yrLabel + ' ▾', function () {
        yearBase = Math.floor(y / 12) * 12;
        mode = mode === 'year' ? 'day' : 'year';
        render();
      }, 'datepanel-pickbtn' + (mode === 'year' ? ' is-open' : '')));
      head.appendChild(titleWrap);

      head.appendChild(btn('>', function () {
        if (mode === 'year') { yearBase += 12; }
        else if (mode === 'month') { view = new Date(y + 1, m, 1); }
        else { view = new Date(y, m + 1, 1); }
        render();
      }));
      panel.appendChild(head);

      if (mode === 'month') {
        var mGrid = document.createElement('div');
        mGrid.className = 'datepanel-grid';
        MONTHS_SHORT.forEach(function (label, idx) {
          mGrid.appendChild(btn(label, function () {
            view = new Date(y, idx, 1);
            mode = 'day';
            render();
          }, idx === m ? 'picked' : ''));
        });
        panel.appendChild(mGrid);
      } else if (mode === 'year') {
        var yGrid = document.createElement('div');
        yGrid.className = 'datepanel-grid';
        for (var yr = yearBase; yr < yearBase + 12; yr++) {
          (function (targetYear) {
            yGrid.appendChild(btn(String(targetYear), function () {
              view = new Date(targetYear, m, 1);
              mode = 'day';
              render();
            }, targetYear === y ? 'picked' : ''));
          })(yr);
        }
        panel.appendChild(yGrid);
      } else {
        var table = document.createElement('table'), tr = document.createElement('tr');
        DAYS.forEach(function (n) { var th = document.createElement('th'); th.textContent = n; tr.appendChild(th); });
        table.appendChild(tr);

        var lead = (new Date(y, m, 1).getDay() + 6) % 7;            // minggu dimulai Senin
        var total = new Date(y, m + 1, 0).getDate(), cell = 0;
        tr = document.createElement('tr');
        for (var i = 0; i < lead; i++, cell++) { tr.appendChild(document.createElement('td')); }
        for (var d = 1; d <= total; d++, cell++) {
          if (cell % 7 === 0 && cell > 0) { table.appendChild(tr); tr = document.createElement('tr'); }
          var ds = fmt(y, m, d), td = document.createElement('td'), b = btn(String(d), pick.bind(null, ds));
          if (ds === start || ds === end) { b.classList.add('picked'); }
          else if (start && end && ds > start && ds < end) { b.classList.add('inrange'); }
          td.appendChild(b); tr.appendChild(td);
        }
        table.appendChild(tr);
        panel.appendChild(table);
      }

      var info = document.createElement('p');
      if (mode === 'month') { info.textContent = 'Pilih bulan untuk tahun ' + y + '.'; }
      else if (mode === 'year') { info.textContent = 'Pilih tahun (' + yearBase + '–' + (yearBase + 11) + ').'; }
      else { info.textContent = !start || end ? 'Klik tanggal awal, lalu tanggal akhir.' : 'Awal: ' + start + '. Klik tanggal akhir.'; }
      panel.appendChild(info);
      panel.appendChild(btn('Hapus filter', function () { start = end = null; apply(); panel.hidden = true; }));
      panel.appendChild(btn('Tutup', function () { panel.hidden = true; }));
    }

    input.addEventListener('click', function (e) {
      e.stopPropagation();
      if (panel.hidden) {
        mode = 'day';
        if (start) { view = new Date(+start.slice(0, 4), +start.slice(5, 7) - 1, 1); }
        render();
      }
      panel.hidden = !panel.hidden;
    });
    panel.addEventListener('click', function (e) { e.stopPropagation(); });
    document.addEventListener('click', function () { panel.hidden = true; });
  };

  // Jam: <span id="clock">
  var clock = document.getElementById('clock');
  if (clock) { setInterval(function () { clock.textContent = new Date().toLocaleTimeString('en-GB'); }, 1000); }
  document.addEventListener('DOMContentLoaded', function () {
    clock = document.getElementById('clock');
    if (clock) { setInterval(function () { clock.textContent = new Date().toLocaleTimeString('en-GB'); }, 1000); }
  });

  /** Grafik sederhana: type 'bar' atau 'line'. series: [{name, data[]}] */
  window.drawChart = function (canvas, type, labels, series) {
    var ctx = canvas.getContext('2d'), W = canvas.width, H = canvas.height;
    var pad = { l: 80, r: 10, t: 28, b: 36 }, pw = W - pad.l - pad.r, ph = H - pad.t - pad.b;
    var colors = type === 'bar' ? ['#22C55E', '#15803D', '#4ADE80'] : ['#16A34A', '#4ADE80', '#15803D'];
    var TXT = '#64748B', TITLE = '#475569', GRID = '#E6ECE8', AXIS = '#CBD5CF';
    ctx.clearRect(0, 0, W, H);
    ctx.font = '11px Inter, "Helvetica Neue", Arial, sans-serif';
    ctx.fillStyle = TXT;
    if (!labels.length) { ctx.fillText('Belum ada data', pad.l, pad.t + 20); return; }

    var max = 1;
    series.forEach(function (s) { s.data.forEach(function (v) { if (v > max) { max = v; } }); });

    for (var i = 0; i <= 4; i++) {
      var y = pad.t + ph - ph * i / 4;
      ctx.strokeStyle = GRID; ctx.beginPath(); ctx.moveTo(pad.l, y); ctx.lineTo(pad.l + pw, y); ctx.stroke();
      ctx.fillStyle = TXT; ctx.fillText(window.rupiah(max * i / 4), 2, y + 4);
    }
    ctx.strokeStyle = AXIS; ctx.beginPath(); ctx.moveTo(pad.l, pad.t); ctx.lineTo(pad.l, pad.t + ph); ctx.lineTo(pad.l + pw, pad.t + ph); ctx.stroke();

    var n = labels.length, step = pw / n, skip = Math.ceil(n / 24);
    labels.forEach(function (l, i) {
      if (i % skip === 0) { ctx.fillStyle = TXT; ctx.fillText(l, pad.l + i * step + 2, pad.t + ph + 16); }
    });

    if (type === 'bar') {
      var bw = step / (series.length + 1);
      series.forEach(function (s, si) {
        ctx.fillStyle = colors[si % colors.length];
        s.data.forEach(function (v, i) {
          var h = ph * v / max;
          ctx.fillRect(pad.l + i * step + bw * (si + 0.5), pad.t + ph - h, bw, h);
        });
      });
    } else {
      series.forEach(function (s, si) {
        ctx.strokeStyle = ctx.fillStyle = colors[si % colors.length];
        ctx.lineWidth = 2;
        ctx.setLineDash(si > 0 ? [6, 4] : []);
        ctx.beginPath();
        s.data.forEach(function (v, i) {
          var x = pad.l + step * (i + 0.5), y = pad.t + ph - ph * v / max;
          if (i === 0) { ctx.moveTo(x, y); } else { ctx.lineTo(x, y); }
        });
        ctx.stroke();
        ctx.setLineDash([]); ctx.lineWidth = 1;
        s.data.forEach(function (v, i) {
          ctx.beginPath(); ctx.arc(pad.l + step * (i + 0.5), pad.t + ph - ph * v / max, 2.5, 0, 6.3); ctx.fill();
        });
      });
    }
    series.forEach(function (s, si) {
      ctx.fillStyle = colors[si % colors.length];
      ctx.fillRect(pad.l + si * 130, 8, 10, 10);
      ctx.fillStyle = TITLE; ctx.fillText(s.name, pad.l + si * 130 + 14, 17);
    });
  };

  // Searchable dropdown [data-select-search]: tombol bergaya <select> (cursor pointer, tidak bisa diketik langsung) + kotak search di dalam panel.
  document.addEventListener('DOMContentLoaded', function () {
    var allWraps = [].slice.call(document.querySelectorAll('[data-select-search]'));
    allWraps.forEach(function (wrap) {
      var hidden = wrap.querySelector('input[type="hidden"]');
      var btn = wrap.querySelector('.ss-btn');
      var panel = wrap.querySelector('.ss-panel');
      var search = wrap.querySelector('.ss-search');
      var empty = wrap.querySelector('.ss-empty');
      var opts = [].slice.call(wrap.querySelectorAll('.ss-opt'));
      var form = wrap.closest('form');

      function filterOpts(q) {
        var n = 0;
        q = (q || '').trim().toLowerCase();
        opts.forEach(function (o) {
          var show = !q || (o.dataset.label || '').toLowerCase().indexOf(q) !== -1;
          o.hidden = !show;
          if (show) { n++; }
        });
        if (empty) { empty.hidden = n > 0; }
      }

      btn.addEventListener('click', function (e) {
        e.stopPropagation();
        var willOpen = panel.hidden;
        allWraps.forEach(function (w) {
          var p = w.querySelector('.ss-panel');
          if (p) { p.hidden = true; }
        });
        if (willOpen) {
          search.value = '';
          search.setCustomValidity('');
          filterOpts('');
          panel.hidden = false;
          search.focus();
        }
      });

      panel.addEventListener('click', function (e) { e.stopPropagation(); });
      search.addEventListener('input', function () {
        search.setCustomValidity('');
        filterOpts(search.value);
      });
      search.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { e.stopPropagation(); panel.hidden = true; btn.focus(); }
      });

      opts.forEach(function (o) {
        o.addEventListener('click', function () {
          var changed = hidden.value !== o.dataset.val;
          hidden.value = o.dataset.val;
          btn.textContent = o.dataset.label;
          btn.classList.remove('is-placeholder');
          opts.forEach(function (x) { x.classList.toggle('is-selected', x === o); });
          search.setCustomValidity('');
          panel.hidden = true;
          if (changed) { hidden.dispatchEvent(new Event('change', { bubbles: true })); }
        });
      });

      document.addEventListener('click', function (e) {
        if (!wrap.contains(e.target)) { panel.hidden = true; }
      });

      if (form && hidden.hasAttribute('required')) {
        form.addEventListener('submit', function (e) {
          if (!hidden.value) {
            e.preventDefault();
            panel.hidden = false;
            filterOpts('');
            search.setCustomValidity('Silakan pilih salah satu opsi.');
            search.reportValidity();
            search.focus();
          }
        });
      }
    });
  });
})();
