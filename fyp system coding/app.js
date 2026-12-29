document.addEventListener('DOMContentLoaded', () => {
  const page = document.body.dataset.page;
  const pageRoutes = {
    dashboard: 'index.php',
    students: 'students.php',
    attendance: 'module.php?type=attendance',
    qr: 'qr-attendance.php',
    checkin: 'class-checkin.php',
    competition: 'module.php?type=competitions',
    achievement: 'module.php?type=achievements',
    belt: 'module.php?type=grading',
    prediction: 'module.php?type=prediction',
    reports: 'module.php?type=reports',
    users: 'users.php',
    account: 'account.php'
  };
  const legacyRoutes = {
    'index.html': pageRoutes.dashboard,
    'Student Interface.html': pageRoutes.students,
    'qr-attendance.html': pageRoutes.qr,
    'competition.html': pageRoutes.competition,
    'achievement.html': pageRoutes.achievement,
    'belt-grading.html': pageRoutes.belt,
    'performance-prediction.html': pageRoutes.prediction,
    'reports.html': pageRoutes.reports,
    'Login.html': 'Login.php',
    'dashboard interface.html': pageRoutes.dashboard
  };
  const resolveRoute = route => window.location.protocol === 'file:'
    ? new URL(route, 'http://localhost:8000/').href
    : route;

  /* ---------- Searchable Student Combobox ---------- */
  document.querySelectorAll('select[name="student_id"]').forEach((select, index) => {
    const field = select.closest('.field');
    if (!field) return;

    const options = Array.from(select.options).filter(option => option.value !== '');
    const selectedOption = options.find(option => option.selected);
    const combo = document.createElement('div');
    combo.className = 'student-combobox';

    const input = document.createElement('input');
    input.id = `${select.id || 'student'}-search-${index}`;
    input.type = 'search';
    input.placeholder = 'Type a student name or ID';
    input.autocomplete = 'off';
    input.required = select.required;
    if (selectedOption) {
      input.value = selectedOption.textContent.trim();
    }
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-expanded', 'false');

    const listbox = document.createElement('div');
    listbox.id = `${input.id}-options`;
    listbox.className = 'student-combobox-options';
    listbox.setAttribute('role', 'listbox');
    listbox.hidden = true;
    input.setAttribute('aria-controls', listbox.id);

    const status = document.createElement('small');
    status.className = 'student-combobox-status sr-only';
    status.id = `${input.id}-status`;
    status.setAttribute('aria-live', 'polite');
    status.textContent = `${options.length} students available`;
    input.setAttribute('aria-describedby', status.id);

    const label = Array.from(field.querySelectorAll('label'))
      .find(candidate => candidate.htmlFor === select.id);
    if (label) label.htmlFor = input.id;

    let matchingOptions = [];
    let activeIndex = -1;

    const closeListbox = () => {
      listbox.hidden = true;
      input.setAttribute('aria-expanded', 'false');
      input.removeAttribute('aria-activedescendant');
      activeIndex = -1;
    };

    const setActiveOption = nextIndex => {
      const optionElements = listbox.querySelectorAll('[role="option"]');
      if (!optionElements.length) return;
      activeIndex = Math.max(0, Math.min(nextIndex, optionElements.length - 1));
      optionElements.forEach((element, optionIndex) => {
        element.setAttribute('aria-selected', String(optionIndex === activeIndex));
      });
      input.setAttribute('aria-activedescendant', optionElements[activeIndex].id);
      optionElements[activeIndex].scrollIntoView({ block: 'nearest' });
    };

    const chooseStudent = option => {
      select.value = option.value;
      input.value = option.textContent.trim();
      input.setCustomValidity('');
      closeListbox();
    };

    const showMatches = () => {
      const query = input.value.trim().toLocaleLowerCase();
      select.value = '';
      input.setCustomValidity(query ? 'Choose a student from the search results.' : '');
      listbox.replaceChildren();
      activeIndex = -1;
      matchingOptions = query
        ? options.filter(option => option.textContent.toLocaleLowerCase().includes(query))
        : options;
      if (!matchingOptions.length) {
        const emptyMessage = document.createElement('div');
        emptyMessage.className = 'student-combobox-empty';
        emptyMessage.textContent = 'No students match that search.';
        listbox.appendChild(emptyMessage);
        status.textContent = 'No matching students';
      } else {
        const visibleOptions = query ? matchingOptions.slice(0, 20) : matchingOptions;
        visibleOptions.forEach((option, optionIndex) => {
          const result = document.createElement('div');
          result.id = `${listbox.id}-option-${optionIndex}`;
          result.className = 'student-combobox-option';
          result.setAttribute('role', 'option');
          result.setAttribute('aria-selected', 'false');
          result.textContent = option.textContent.trim();
          result.addEventListener('pointerdown', event => event.preventDefault());
          result.addEventListener('click', () => chooseStudent(option));
          listbox.appendChild(result);
        });
        status.textContent = !query
          ? `${matchingOptions.length} students; type to filter`
          : matchingOptions.length > 20
          ? `Showing 20 of ${matchingOptions.length} matches; type more to narrow.`
          : `${matchingOptions.length} matching student${matchingOptions.length === 1 ? '' : 's'}`;
      }

      listbox.hidden = false;
      input.setAttribute('aria-expanded', 'true');
    };

    input.addEventListener('input', showMatches);
    input.addEventListener('focus', showMatches);
    input.addEventListener('keydown', event => {
      if (event.key === 'ArrowDown' && !listbox.hidden) {
        event.preventDefault();
        setActiveOption(activeIndex + 1);
      } else if (event.key === 'ArrowUp' && !listbox.hidden) {
        event.preventDefault();
        setActiveOption(activeIndex - 1);
      } else if (event.key === 'Enter' && !listbox.hidden) {
        if (activeIndex >= 0) {
          event.preventDefault();
          chooseStudent(matchingOptions[activeIndex]);
        } else if (matchingOptions.length === 1) {
          event.preventDefault();
          chooseStudent(matchingOptions[0]);
        } else {
          event.preventDefault();
        }
      } else if (event.key === 'Escape' && !listbox.hidden) {
        event.preventDefault();
        closeListbox();
      }
    });
    input.addEventListener('blur', () => {
      window.setTimeout(closeListbox, 120);
    });

    select.required = false;
    select.hidden = true;
    select.tabIndex = -1;
    select.setAttribute('aria-hidden', 'true');
    field.insertBefore(combo, select);
    combo.append(input, listbox, status, select);
  });

  if (page === 'competition' && document.querySelector('input[name="location"]')) {
    const locationPickerScript = document.createElement('script');
    locationPickerScript.src = 'competition-location-picker.js';
    document.body.appendChild(locationPickerScript);
  }

  document.querySelectorAll('.nav a').forEach(link => {
    link.classList.toggle('active', link.dataset.page === page);
  });

  document.querySelectorAll('a[href]').forEach(link => {
    const target = link.getAttribute('href');
    if (legacyRoutes[target]) {
      link.setAttribute('href', resolveRoute(legacyRoutes[target]));
      if (target === 'qr-attendance.html') link.textContent = 'Attendance';
    } else if (
      target
      && window.location.protocol === 'file:'
      && !/^(?:[a-z][a-z\d+.-]*:|\/\/|#)/i.test(target)
      && /\.php(?:[?#]|$)/i.test(target)
    ) {
      link.setAttribute('href', resolveRoute(target));
    }
  });

  /* ---------- Responsive Mobile / Tablet Sidebar Drawer & Topbar ---------- */
  const sidebar = document.querySelector('.sidebar');
  const backdrop = document.querySelector('[data-sidebar-backdrop]');
  const closeButton = document.querySelector('[data-sidebar-close]');
  const topbar = document.querySelector('.topbar');

  let menuToggle = null;
  const setDrawerOpen = open => {
    if (!sidebar) return;
    sidebar.classList.toggle('is-open', open);
    document.body.classList.toggle('nav-drawer-open', open);
    if (menuToggle) menuToggle.setAttribute('aria-expanded', String(open));
    if (backdrop) {
      if (open) {
        backdrop.hidden = false;
        requestAnimationFrame(() => backdrop.classList.add('is-visible'));
      } else {
        backdrop.classList.remove('is-visible');
        window.setTimeout(() => {
          if (!sidebar.classList.contains('is-open')) backdrop.hidden = true;
        }, 200);
      }
    }
  };

  if (topbar && topbar.firstElementChild) {
    const leading = document.createElement('div');
    leading.className = 'topbar-leading';

    if (sidebar) {
      menuToggle = document.createElement('button');
      menuToggle.className = 'menu-toggle';
      menuToggle.type = 'button';
      menuToggle.setAttribute('aria-label', 'Open navigation menu');
      menuToggle.setAttribute('aria-controls', sidebar.id || 'app-sidebar');
      menuToggle.setAttribute('aria-expanded', 'false');
      menuToggle.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>';
      menuToggle.addEventListener('click', () => setDrawerOpen(!sidebar.classList.contains('is-open')));
      leading.append(menuToggle);
    }

    if (page !== 'dashboard') {
      const backButton = document.createElement('button');
      backButton.className = 'back-button';
      backButton.type = 'button';
      backButton.innerHTML = '<span aria-hidden="true">&larr;</span><span class="back-label">Back</span>';
      backButton.setAttribute('aria-label', 'Go back to the previous page');
      backButton.addEventListener('click', () => {
        const previousPage = document.referrer ? new URL(document.referrer) : null;
        const canGoBack = previousPage && (
          window.location.protocol === 'file:'
            ? previousPage.protocol === 'file:'
            : previousPage.origin === window.location.origin
        );
        if (canGoBack) {
          window.history.back();
          return;
        }
        window.location.assign(resolveRoute(pageRoutes.dashboard));
      });
      leading.append(backButton);
    }

    const titleNode = topbar.firstElementChild;
    titleNode.classList.add('topbar-title');
    leading.append(titleNode);
    topbar.prepend(leading);
  }

  if (closeButton) {
    closeButton.addEventListener('click', () => setDrawerOpen(false));
  }
  if (backdrop) {
    backdrop.addEventListener('click', () => setDrawerOpen(false));
  }
  if (sidebar) {
    sidebar.querySelectorAll('.nav a').forEach(link => {
      link.addEventListener('click', () => {
        if (window.innerWidth <= 960) setDrawerOpen(false);
      });
    });
  }
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && sidebar && sidebar.classList.contains('is-open')) {
      setDrawerOpen(false);
    }
  });
  window.addEventListener('resize', () => {
    if (window.innerWidth > 960 && sidebar && sidebar.classList.contains('is-open')) {
      setDrawerOpen(false);
    }
  });

  document.querySelectorAll('[data-today]').forEach(element => {
    element.textContent = new Date().toISOString().slice(0, 10);
  });

  document.querySelectorAll('form:not([method="post" i]):not([data-live-form])').forEach(form => {
    form.addEventListener('submit', event => {
      event.preventDefault();
      if (page === 'students' && form.querySelector('[name="q"]')) {
        const destination = new URL(resolveRoute(pageRoutes.students), window.location.href);
        const query = new FormData(form).get('q');
        if (query !== null) destination.searchParams.set('q', String(query));
        window.location.assign(destination.href);
        return;
      }

      const notice = form.querySelector('.form-notice') || document.createElement('div');
      notice.className = 'notice notice-yellow form-notice';
      notice.textContent = 'This preview form does not save to the database. Use the live form: ';
      const link = document.createElement('a');
      link.href = resolveRoute(pageRoutes[page] || pageRoutes.dashboard);
      link.textContent = 'Open database-backed page';
      notice.appendChild(link);
      if (!notice.parentElement) form.appendChild(notice);
    });
  });

  document.querySelectorAll('[data-demo], [data-page-action]').forEach(button => {
    button.addEventListener('click', () => {
      const route = pageRoutes[page];
      if (route) {
        window.location.assign(resolveRoute(route));
        return;
      }

      const target = document.getElementById(button.dataset.demo || button.dataset.pageAction);
      if (target) {
        target.textContent = 'No database-backed page is configured for this action.';
        target.classList.add('notice-yellow');
      }
    });
  });
});
