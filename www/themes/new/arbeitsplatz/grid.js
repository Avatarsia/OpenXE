(() => {
  'use strict';
  const root = document.getElementById('oxe-workplace');
  if (!root) return;
  const byId = (name) => root.querySelector('#wp-' + name);
  const work = byId('work');
  const dialog = byId('chooser');
  const panels = Array.from(work.querySelectorAll('.panel[data-widget]'));
  const keys = panels.map((p) => p.dataset.widget);
  const titles = Object.fromEntries(
    panels.map((p) => [p.dataset.widget, p.querySelector('.head h2').textContent.trim()])
  );
  const storageKey = 'openxe.workplace.v1.' + root.dataset.user + '.' + keys.join(',');
  const columns = 48,
    gap = 12;
  let unit = gap;
  const copy = (o) => JSON.parse(JSON.stringify(o));
  const clamp = (v, l, h) => Math.max(l, Math.min(v, h));
  const small = () => work.clientWidth < 760;
  const mode = () => (small() ? 'mobile' : 'desktop');
  const pitch = () => (work.clientWidth + gap) / columns;
  const end = (r) => r.y + r.h,
    right = (r) => r.x + r.w;
  const overlaps = (a, b) => a.x < right(b) && b.x < right(a) && a.y < end(b) && b.y < end(a);
  const minH = (k) => (['favorites', 'system'].includes(k) ? 8 : 13);

  function defaults() {
    const hidden = keys.filter((k) => k === 'system');
    const rects = {},
      heights = {};
    let y = 0;
    // Missing permissions can remove either side of a row.
    function row(names, h) {
      const available = names.filter((k) => keys.includes(k));
      if (!available.length) return;
      available.forEach((key, i) => {
        rects[key] = { x: i ? 28 : 0, y, w: available.length === 1 ? columns : i ? 20 : 28, h };
        if (key !== 'favorites') heights[key] = h;
      });
      y += h;
    }
    row(['favorites'], 10);
    row(['docs', 'tickets'], 28);
    row(['dues', 'agenda'], 15);
    row(['system'], 10);
    return { desktop: { hidden, rects }, mobile: { hidden: [...hidden], order: [...keys], heights } };
  }
  function loadLayout() {
    try {
      const state = JSON.parse(localStorage.getItem(storageKey));
      if (!state) return defaults();
      const { desktop: d, mobile: m } = state;
      const valid = (n, min, max) => Number.isInteger(n) && n >= min && n <= max;
      if (
        ![m.hidden, d.hidden, m.order].every((a) => Array.isArray(a) && a.every((k) => keys.includes(k))) ||
        m.order.length !== keys.length ||
        new Set(m.order).size !== keys.length
      )
        return defaults();
      for (const k of keys) {
        const r = d.rects[k];
        if (
          !valid(r.x, 0, columns - 16) ||
          !valid(r.y, 0, 5000) ||
          !valid(r.w, 16, columns - r.x) ||
          !valid(r.h, minH(k), 64) ||
          !valid(m.heights[k] ?? 16, minH(k), 64)
        )
          return defaults();
      }
      clearSpace(d);
      return state;
    } catch {
      return defaults();
    }
  }
  const visibleKeys = (s) => keys.filter((k) => !s.hidden.includes(k));
  const standard = defaults().desktop.rects;
  let layout = loadLayout(),
    before,
    editing = false,
    drag = null,
    historyStack = [];

  function rectangles(state) {
    if (!small()) return state.desktop.rects;
    const s = state.mobile,
      out = {};
    let y = 0;
    for (const k of s.order) {
      if (s.hidden.includes(k)) continue;
      const h = s.heights[k] ?? (work.clientWidth <= 351 ? 26 : 16);
      out[k] = { x: 0, y, w: columns, h };
      y += h;
    }
    return out;
  }
  // Scale grid coordinates, never the saved layout. A taller custom layout can still scroll.
  function fitRows() {
    if (drag) return;
    unit = gap;
    const style = getComputedStyle(root);
    if (!small() && style.getPropertyValue('--wp-fit')) {
      // Count a shared row once, even when permissions or preferences hide one widget.
      const visible = visibleKeys(layout.desktop);
      const rows = new Map(visible.map((k) => [standard[k].y, standard[k].h]));
      const count = [...rows.values()].reduce((sum, h) => sum + h, 0);
      const top = work.getBoundingClientRect().top + window.scrollY;
      const available = Math.floor(innerHeight - top - parseFloat(style.paddingBottom));
      unit = visible.some((k) => k !== 'favorites' && k !== 'system')
        ? Math.max(gap, (available + gap) / count)
        : parseFloat(style.fontSize);
    }
    work.style.setProperty('--wp-row', unit + 'px');
  }
  function position(node, r) {
    const step = pitch(),
      left = Math.round(r.x * step),
      top = Math.round(r.y * unit);
    Object.assign(node.style, {
      left: left + 'px',
      top: top + 'px',
      width: Math.round(right(r) * step) - left - gap + 'px',
      height: Math.round(end(r) * unit) - top - gap + 'px',
    });
  }
  function paint() {
    if (!work.clientWidth) return;
    fitRows();
    const s = layout[mode()],
      rects = rectangles(layout);
    let bottom = 0;
    for (const p of panels) {
      p.hidden = s.hidden.includes(p.dataset.widget);
      if (p.hidden) continue;
      const r = rects[p.dataset.widget];
      position(p, r);
      bottom = Math.max(bottom, end(r));
    }
    work.style.height = Math.max(0, Math.round(Math.max(bottom, drag?.floor || 0) * unit) - gap) + 'px';
    byId('empty').hidden = bottom > 0;
    byId('undo').disabled = !historyStack.length;
    const hint = small()
      ? 'Kopfzeile ziehen für die Reihenfolge. Unten die Höhe ändern.'
      : 'Zum Verschieben die Kopfzeile ziehen. Größe an den unteren Ecken ändern. Auch mit Pfeiltasten möglich.';
    if (byId('instruction').textContent !== hint) byId('instruction').textContent = hint;
  }
  function remember(state) {
    if (JSON.stringify(state) === JSON.stringify(layout)) return;
    historyStack.push(state);
    if (historyStack.length > 60) historyStack.shift();
  }
  function update(change) {
    if (drag) return;
    const previous = copy(layout);
    change(layout[mode()]);
    remember(previous);
    paint();
  }
  function undo() {
    if (!historyStack.length || drag) return;
    layout = historyStack.pop();
    paint();
  }
  function edit(on) {
    editing = on;
    if (on) before = copy(layout);
    historyStack = [];
    root.classList.toggle('editing', on);
    byId('toolbar').hidden = !on;
    byId('pages')
      .querySelectorAll('button')
      .forEach((b) => (b.disabled = on));
    byId('dimensions').textContent = '';
    paint();
    byId(on ? 'widgets' : 'edit').focus({ preventScroll: true });
  }
  function save() {
    finish(false);
    let msg = 'Layout in diesem Browser gespeichert.';
    try {
      localStorage.setItem(storageKey, JSON.stringify(layout));
    } catch {
      msg = 'Lokaler Speicher gesperrt. Das Layout gilt nur bis zum Neuladen.';
    }
    edit(false);
    notify(msg);
  }
  function sorted(s) {
    return visibleKeys(s).sort((a, b) => s.rects[a].y - s.rects[b].y || s.rects[a].x - s.rects[b].x);
  }
  function clearSpace(s, focus) {
    const rects = s.rects,
      placed = [];
    const order = sorted(s);
    if (focus) order.unshift(...order.splice(order.indexOf(focus), 1));
    for (const k of order) {
      const r = rects[k];
      // Try the closest horizontal gap before moving the widget down.
      for (let pass = 0; pass <= placed.length; pass++) {
        const conflicts = placed.filter((t) => overlaps(r, t));
        if (!conflicts.length) break;
        const cols = placed.flatMap((t) => [t.x - r.w, right(t)]).filter((x) => x >= 0 && x + r.w <= columns);
        cols.sort((a, b) => Math.abs(a - r.x) - Math.abs(b - r.x));
        const slot = cols.find((x) => placed.every((t) => !overlaps({ ...r, x }, t)));
        if (slot !== undefined) {
          r.x = slot;
          break;
        }
        r.y = Math.min(...conflicts.map(end));
      }
      placed.push(r);
    }
  }
  function selectPanels(hidden) {
    update((s) => {
      if (!small()) {
        const was = s.hidden,
          rects = s.rects;
        const removed = hidden.filter((k) => !was.includes(k));
        const adding = was.filter((k) => !hidden.includes(k));
        s.hidden = hidden;
        // Close empty vertical space after hiding a widget.
        if (removed.length || adding.length === visibleKeys(s).length) {
          const order = sorted(s).filter((k) => removed.length === 0 || !adding.includes(k)),
            above = [];
          for (const k of order) {
            const r = rects[k];
            const touching = above.filter((t) => t.x < right(r) && right(t) > r.x);
            r.y = Math.max(0, ...touching.map(end));
            above.push(r);
          }
        }
        for (const k of adding) {
          const r = rects[k];
          if (k === 'system')
            r.y = Math.max(
              0,
              ...visibleKeys(s)
                .filter((j) => j !== k)
                .map((j) => end(rects[j]))
            );
        }
        clearSpace(s);
      } else s.hidden = hidden;
    });
  }

  let timer;
  function notify(msg) {
    const notice = byId('notice');
    notice.textContent = msg;
    notice.hidden = false;
    clearTimeout(timer);
    timer = setTimeout(() => (notice.hidden = true), 4500);
  }

  function choose() {
    finish(false);
    const options = byId('options');
    options.replaceChildren();
    for (const key of keys) {
      const label = document.createElement('label');
      label.className = 'rowcheck';
      const input = document.createElement('input');
      input.type = 'checkbox';
      input.dataset.show = key;
      input.checked = !layout[mode()].hidden.includes(key);
      label.append(input, titles[key]);
      options.append(label);
    }
    dialog.returnValue = '';
    dialog.showModal();
  }
  dialog.addEventListener('close', () => {
    if (dialog.returnValue === 'apply') {
      const unchecked = dialog.querySelectorAll('[data-show]:not(:checked)');
      selectPanels(Array.from(unchecked, (input) => input.dataset.show));
    }
  });
  function changeRect(state, key, action, dx, dy, exactY) {
    const rects = rectangles(state),
      orig = rects[key],
      isMove = action === 'move';
    if (small()) {
      const m = state.mobile;
      if (isMove) {
        const order = m.order.filter((k) => !m.hidden.includes(k));
        const start = order.indexOf(key);
        order.splice(start, 1);
        const index =
          exactY === undefined
            ? clamp(start + dy, 0, order.length)
            : order.filter((k) => exactY >= rects[k].y + rects[k].h / 2).length;
        order.splice(index, 0, key);
        let i = 0;
        m.order = m.order.map((k) => (m.hidden.includes(k) ? k : order[i++]));
      } else m.heights[key] = clamp(orig.h + dy, minH(key), 64);
      return;
    }
    const s = state.desktop,
      r = { ...orig },
      other = visibleKeys(s)
        .filter((k) => k !== key)
        .map((k) => rects[k]);
    if (isMove) {
      r.x = clamp(orig.x + dx, 0, columns - r.w);
      const limit = Math.max(end(orig), ...other.map(end)) + 6;
      r.y = clamp(orig.y + dy, 0, limit);
      if (orig.w === columns) {
        // Swap a full-width strip with adjacent rows without leaving an empty band.
        let start = orig.y;
        for (let i = 0; i < other.length && dy; i++) {
          const row = other.filter((t) => (dy > 0 ? t.y === start + r.h : end(t) === start));
          if (
            !row.length ||
            !row.every((t) => t.h === row[0].h) ||
            row.reduce((w, t) => w + t.w, 0) !== columns
          )
            break;
          const jump = Math.sign(dy) * row[0].h;
          if (
            Math.abs(orig.y + dy - start) < Math.abs(jump) / 2 ||
            Math.sign(orig.y + dy - start) !== Math.sign(dy)
          )
            break;
          for (const t of row) t.y -= Math.sign(dy) * r.h;
          r.y = start += jump;
        }
        rects[key] = r;
        clearSpace(s, key);
        return;
      }
      const peer = other.find(
        (t) =>
          t.y === orig.y &&
          t.h === orig.h &&
          (right(t) === orig.x || right(orig) === t.x) &&
          Math.abs(r.y - t.y) < 3 &&
          Math.abs(dx) >= Math.min(t.w, r.w) / 2 &&
          Math.sign(dx) === Math.sign(t.x - orig.x)
      );
      if (peer) {
        const x = Math.min(peer.x, orig.x);
        r.y = peer.y;
        r.x = dx > 0 ? x + peer.w : x;
        peer.x = dx > 0 ? x : x + r.w;
      } else {
        const vertical = other.find(
          (t) =>
            t.x === orig.x &&
            t.w === orig.w &&
            (end(t) === orig.y || end(orig) === t.y) &&
            Math.abs(r.x - orig.x) < 2 &&
            Math.abs(dy) >= Math.min(t.h, r.h) / 2 &&
            Math.sign(dy) === Math.sign(t.y - orig.y)
        );
        if (vertical) {
          const y = Math.min(vertical.y, orig.y);
          r.x = vertical.x;
          r.y = dy > 0 ? y + vertical.h : y;
          vertical.y = dy > 0 ? y : y + r.h;
        }
      }
    } else {
      const left = action === 'left';
      if (left) {
        r.x = clamp(orig.x + dx, 0, right(orig) - 16);
        r.w = right(orig) - r.x;
      } else r.w = clamp(orig.w + dx, 16, columns - orig.x);
      r.h = clamp(orig.h + dy, minH(key), 64);
      for (const t of other) {
        if (t.y === orig.y) {
          if (left && right(t) === orig.x && r.x - t.x >= 16) t.w = r.x - t.x;
          if (!left && t.x === right(orig) && right(t) - right(r) >= 16) {
            t.w = right(t) - right(r);
            t.x = right(r);
          }
        }
        if (t.y >= end(orig) && t.x < right(orig) && right(t) > orig.x) t.y += r.h - orig.h;
      }
    }
    rects[key] = r;
    clearSpace(s, key);
  }

  function measure(p) {
    byId('dimensions').textContent =
      titles[p.dataset.widget] + ' · ' + p.offsetWidth + ' × ' + p.offsetHeight + ' px';
  }
  function kind(el) {
    return el.classList.contains('sizer') ? (el.classList.contains('left') ? 'left' : 'right') : 'move';
  }
  function start(e) {
    const el = e.target.closest('.head,.sizer');
    if (!editing || drag || !el || e.target.closest('.hideWidget') || e.button !== 0 || !e.isPrimary) return;
    const p = el.closest('.panel'),
      action = kind(el);
    const grip = action === 'move' ? el.querySelector('.handle') : el;
    grip.focus({ preventScroll: true });
    grip.setPointerCapture(e.pointerId);
    e.preventDefault();
    drag = {
      grip,
      p,
      action,
      id: e.pointerId,
      x: e.clientX,
      y: e.clientY,
      fromX: e.clientX,
      fromY: e.clientY,
      scroll: window.scrollY,
      base: copy(layout),
      floor: (work.offsetHeight + gap) / unit,
      rect: rectangles(layout)[p.dataset.widget],
      moved: false,
    };
    root.classList.add('dragging');
  }
  function track() {
    const d = drag,
      key = d.p.dataset.widget;
    const x = d.x - d.fromX,
      y = d.y - d.fromY + window.scrollY - d.scroll;
    if (!d.moved && Math.hypot(x, y) < 4) return;
    d.moved = true;
    const dx = Math.round(x / pitch()),
      dy = Math.round(y / unit);
    layout = copy(d.base);
    const pointer = (d.y - work.getBoundingClientRect().top) / unit;
    changeRect(layout, key, d.action, dx, dy, pointer);
    d.p.classList.add('moving');
    paint();
    const r = rectangles(layout)[key];
    if (d.action === 'move') {
      position(byId('target'), r);
      byId('target').hidden = false;
      const px = clamp(d.rect.x * pitch() + x, 0, work.clientWidth - d.p.offsetWidth);
      const py = clamp(d.rect.y * unit + y, 0, work.offsetHeight - d.p.offsetHeight);
      d.p.style.transform =
        'translate(' + Math.round(px - d.p.offsetLeft) + 'px,' + Math.round(py - d.p.offsetTop) + 'px)';
    }
    measure(d.p);
  }
  function scrollEdge() {
    if (!drag) return;
    const edge = byId('toolbar').getBoundingClientRect().bottom + 24;
    const step = drag.y < edge && drag.y < innerHeight / 2 ? -10 : drag.y > innerHeight - 36 ? 10 : 0;
    if (step && drag.moved) {
      const at = window.scrollY;
      window.scrollBy(0, step);
      if (at !== window.scrollY) track();
    }
    drag.frame = requestAnimationFrame(scrollEdge);
  }
  function finish(keep) {
    if (!drag) return;
    const d = drag;
    drag = null;
    cancelAnimationFrame(d.frame);
    if (d.grip.hasPointerCapture(d.id)) d.grip.releasePointerCapture(d.id);
    if (!keep) layout = d.base;
    else remember(d.base);
    d.p.style.transform = '';
    d.p.classList.remove('moving');
    root.classList.remove('dragging');
    byId('target').hidden = true;
    byId('dimensions').textContent = '';
    paint();
  }

  function handle(type, label, icon) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = type;
    button.title = label + (icon === 'cross' ? '' : ' · Ziehen oder Pfeiltasten');
    button.setAttribute('aria-label', button.title);
    const ns = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(ns, 'svg');
    const use = document.createElementNS(ns, 'use');
    use.setAttribute('href', './themes/new/arbeitsplatz/symbols.svg#' + icon);
    svg.setAttribute('aria-hidden', 'true');
    svg.append(use);
    button.append(svg);
    return button;
  }
  for (const p of panels) {
    const name = titles[p.dataset.widget],
      head = p.querySelector('.head');
    head.prepend(handle('handle', name + ' verschieben', 'grip'));
    const hide = handle('hideWidget', name + ' ausblenden', 'cross');
    hide.dataset.hide = p.dataset.widget;
    head.append(hide);
    p.append(
      handle('sizer left', name + ' links unten skalieren', 'resize'),
      handle('sizer', name + ' rechts unten skalieren', 'resize')
    );
  }
  byId('edit').onclick = () => edit(true);
  byId('cancel').onclick = () => {
    finish(false);
    layout = before;
    edit(false);
  };
  byId('save').onclick = save;
  byId('undo').onclick = undo;
  byId('reset').onclick = () =>
    update(() => {
      layout[mode()] = defaults()[mode()];
    });
  byId('widgets').onclick = choose;
  byId('addWidgets').onclick = () => {
    if (!editing) edit(true);
    choose();
  };
  work.addEventListener('click', (e) => {
    const b = e.target.closest('[data-hide]');
    if (b && editing) {
      selectPanels([...layout[mode()].hidden, b.dataset.hide]);
      byId('widgets').focus({ preventScroll: true });
    }
  });
  work.addEventListener('pointerdown', (e) => {
    start(e);
    if (drag && drag.id === e.pointerId) drag.frame = requestAnimationFrame(scrollEdge);
  });
  work.addEventListener('pointermove', (e) => {
    if (!drag || drag.id !== e.pointerId) return;
    drag.x = e.clientX;
    drag.y = e.clientY;
    track();
  });
  work.addEventListener('pointerup', (e) => {
    if (drag?.id === e.pointerId) finish(true);
  });
  for (const type of ['pointercancel', 'lostpointercapture'])
    work.addEventListener(type, (e) => {
      if (drag?.id === e.pointerId) finish(false);
    });
  window.addEventListener('blur', () => finish(false));
  document.addEventListener('keydown', (e) => {
    if (drag && e.key === 'Escape') {
      e.preventDefault();
      finish(false);
    }
  });
  work.addEventListener('keydown', (e) => {
    if (!editing || drag || !e.target.matches('.handle,.sizer')) return;
    const diff = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[e.key];
    if (!diff) return;
    e.preventDefault();
    const p = e.target.closest('.panel');
    update(() => changeRect(layout, p.dataset.widget, kind(e.target), ...diff));
    measure(p);
  });
  work.addEventListener('focusout', () => {
    if (!drag) byId('dimensions').textContent = '';
  });

  root.addEventListener('keydown', (e) => {
    if (
      editing &&
      !dialog.open &&
      !drag &&
      (e.ctrlKey || e.metaKey) &&
      e.key === 'z' &&
      !e.target.matches('input,textarea,[contenteditable]')
    ) {
      e.preventDefault();
      undo();
    }
  });
  let width = work.clientWidth, height = innerHeight;
  function resize() {
    if (width === work.clientWidth && height === innerHeight) return;
    // A scrollbar can appear while resizing. Cancel only when switching layouts.
    if (drag && (!work.clientWidth || width < 760 !== small())) finish(false);
    width = work.clientWidth;
    height = innerHeight;
    paint();
  }
  new ResizeObserver(resize).observe(work);
  window.addEventListener('resize', resize);
  paint();
})();
