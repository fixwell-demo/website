/**
 * Opens and closes the header menu on narrow screens. The stylesheet collapses it
 * when the fx-js class is on <html>; without scripts the menu is simply open.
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

  toggle.addEventListener('click', () => {
    setOpen(toggle.getAttribute('aria-expanded') !== 'true');
  });
  header.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && toggle.getAttribute('aria-expanded') === 'true') {
      setOpen(false);
      toggle.focus();
    }
  });
  // Tells the inline script in the head that the collapsed menu can be opened.
  document.documentElement.classList.add('fx-nav-ready');
})();
