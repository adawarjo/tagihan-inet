if ('serviceWorker' in navigator) {
  window.addEventListener('load', () => {
    navigator.serviceWorker.register('./sw.js').catch(error => {
      console.error('PWA service worker registration failed:', error);
    });
  });
}

const menuToggle = document.getElementById('menu-toggle');
if (menuToggle) {
  const storageKey = 'nettagih-menu-hidden';
  try {
    const hidden = localStorage.getItem(storageKey) === 'true';
    document.body.classList.toggle('menu-collapsed', hidden);
    menuToggle.setAttribute('aria-expanded', String(!hidden));
  } catch (_) {}

  menuToggle.addEventListener('click', () => {
    const hidden = document.body.classList.toggle('menu-collapsed');
    menuToggle.setAttribute('aria-expanded', String(!hidden));
    try {
      localStorage.setItem(storageKey, String(hidden));
    } catch (_) {}
  });
}
