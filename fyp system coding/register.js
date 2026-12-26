document.addEventListener('DOMContentLoaded', () => {
  const password = document.getElementById('password');
  const confirmation = document.getElementById('confirm_password');
  if (!password || !confirmation) return;

  const passwordToggles = document.querySelectorAll('.password-toggle');
  passwordToggles.forEach(toggle => {
    toggle.addEventListener('click', () => {
      const input = document.getElementById(toggle.getAttribute('aria-controls'));
      if (!input) return;
      const showPassword = input.type === 'password';
      input.type = showPassword ? 'text' : 'password';
      toggle.textContent = showPassword ? 'Hide' : 'Show';
      toggle.setAttribute('aria-pressed', String(showPassword));
    });
  });

  const validatePassword = () => {
    const hasLetter = /\p{L}/u.test(password.value);
    const hasSymbol = /[^\p{L}\p{N}\s]/u.test(password.value);
    password.setCustomValidity(
      password.value && (!hasLetter || !hasSymbol)
        ? 'Use more than 8 characters, including one letter and one special symbol.'
        : ''
    );
  };
  const validateConfirmation = () => {
    confirmation.setCustomValidity(
      confirmation.value && confirmation.value !== password.value
        ? 'The passwords do not match.'
        : ''
    );
  };

  password.addEventListener('input', () => {
    validatePassword();
    validateConfirmation();
  });
  confirmation.addEventListener('input', validateConfirmation);
});
