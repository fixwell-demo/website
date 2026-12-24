/**
 * Collapses the header menu behind the toggle on narrow screens.
 * Without this script the menu is simply open.
 */
(() => {
  const header = document.querySelector('.fx-header');
  const toggle = header?.querySelector('.fx-nav-toggle');
  if (!toggle) {
    return;
  }

  const setOpen = (open) => {
    toggle.setAttribute('aria-expanded', String(open));
    header.classList.toggle('is-open', open);
  };

  header.classList.add('is-collapsible');
  toggle.hidden = false;
  toggle.addEventListener('click', () => {
    setOpen(toggle.getAttribute('aria-expanded') !== 'true');
  });
  header.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && toggle.getAttribute('aria-expanded') === 'true') {
      setOpen(false);
      toggle.focus();
    }
  });
})();
