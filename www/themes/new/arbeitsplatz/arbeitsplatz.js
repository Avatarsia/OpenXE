(() => {
  'use strict';
  const root = document.getElementById('oxe-workplace');
  if (!root) return;

  const views = root.querySelectorAll('#wp-pages button');
  for (const button of views) {
    button.addEventListener('click', () => {
      for (const tab of views) {
        tab.setAttribute('aria-pressed', String(tab === button));
        document.getElementById(tab.getAttribute('aria-controls')).hidden = tab !== button;
      }
      document.getElementById('wp-edit').hidden = document.getElementById('wp-home').hidden;
    });
  }

  for (const tabs of root.querySelectorAll('.tabline')) {
    const list = tabs.nextElementSibling;
    const buttons = tabs.querySelectorAll('button');
    for (const button of buttons) {
      button.addEventListener('click', () => {
        for (const tab of buttons) tab.setAttribute('aria-pressed', String(tab === button));
        for (const row of list.querySelectorAll('[data-group]')) {
          row.hidden = button.dataset.filter !== 'all' && button.dataset.filter !== row.dataset.group;
        }
        list.querySelector('.empty').hidden = !!list.querySelector('[data-group]:not([hidden])');
        list.scrollTop = 0;
      });
    }
  }

  const menu = root.querySelector('details');
  if (menu) {
    document.addEventListener('click', event => {
      if (!menu.contains(event.target)) menu.open = false;
    });
    menu.addEventListener('keydown', event => {
      if (event.key === 'Escape') {
        menu.open = false;
        menu.querySelector('summary').focus();
      }
    });
  }

  // Keep the existing menu, links, counters and event handlers in place.
  const navigation = new Set([
    'tickets', 'aufgaben', 'wiedervorlage', 'kalender', 'stammdaten', 'verkauf',
    'beschaffung', 'logistik', 'buchhaltung', 'controlling', 'verwaltung',
    'reparatur', 'system', 'meinbereich', 'hilfe'
  ]);
  for (const label of document.querySelectorAll('#sidebar .sidebar-list .title')) {
    const key = label.textContent.toLowerCase().replace(/\s/g, '');
    const svg = label.previousElementSibling;
    if (!navigation.has(key) || svg?.localName !== 'svg') continue;
    const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
    use.setAttribute('href', './themes/new/arbeitsplatz/symbols.svg#nav-' + key);
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden', 'true');
    svg.classList.add('wp-icon');
    svg.replaceChildren(use);
  }
})();
