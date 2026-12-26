/* belt grading page interactions */
document.addEventListener('DOMContentLoaded', () => {
  document.body.classList.add('page-grading');
  document.querySelectorAll('[data-page-action]').forEach(button => button.addEventListener('click', () => {
    const target = document.getElementById(button.dataset.pageAction);
    if (target) target.textContent = 'Ready for your data. Connect the database to save records.';
  }));
});
