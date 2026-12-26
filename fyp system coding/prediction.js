/* performance prediction page interactions */
document.addEventListener('DOMContentLoaded', () => {
  const livePage = 'module.php?type=prediction';
  const destination = window.location.protocol === 'file:'
    ? new URL(livePage, 'http://localhost:8000/').href
    : livePage;
  window.location.replace(destination);
});
