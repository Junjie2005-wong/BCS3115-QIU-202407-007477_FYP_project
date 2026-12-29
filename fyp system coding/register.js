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

  const strengthFill = document.getElementById('pw-strength-fill');
  const strengthText = document.getElementById('pw-strength-text');

  const updateStrength = () => {
    if (!strengthFill || !strengthText) return;
    const val = password.value;
    const hasLen = [...val].length > 8;
    const hasLetter = /\p{L}/u.test(val);
    const hasSymbol = /[^\p{L}\p{N}\s]/u.test(val);
    const hasNum = /\d/.test(val);
    let score = 0;
    if (hasLen) score += 1;
    if (hasLetter) score += 1;
    if (hasSymbol) score += 1;
    if (hasNum && [...val].length >= 12) score += 1;

    const widths = ['0%', '28%', '55%', '82%', '100%'];
    const classes = ['', 'pw-weak', 'pw-fair', 'pw-good', 'pw-strong'];
    const texts = [
      'Use more than 8 characters, including one letter and one special symbol (e.g., ! or #).',
      'Weak — add more characters, a letter, and a special symbol.',
      'Fair — make sure it has >8 characters, a letter, and a symbol.',
      'Strong password — meets all academy security requirements.',
      'Very strong password — great choice.'
    ];
    strengthFill.style.width = val ? widths[score] : '0%';
    strengthFill.className = val ? classes[score] : '';
    strengthText.textContent = val ? texts[score] : texts[0];
  };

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
    updateStrength();
  });
  confirmation.addEventListener('input', validateConfirmation);
});
