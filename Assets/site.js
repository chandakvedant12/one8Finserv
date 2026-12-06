    (() => {
      const $ = (selector, parent = document) => parent.querySelector(selector);
      const $$ = (selector, parent = document) => Array.from(parent.querySelectorAll(selector));

      // Reading progress gives visitors a quiet sense of place on a long page.
      const progressFill = $('#scrollProgress');
      const updateScrollProgress = () => {
        const scrollable = document.documentElement.scrollHeight - window.innerHeight;
        const progress = scrollable > 0 ? window.scrollY / scrollable * 100 : 0;
        progressFill.style.width = Math.min(100, Math.max(0, progress)) + '%';
      };
      window.addEventListener('scroll', updateScrollProgress, { passive: true });
      window.addEventListener('resize', updateScrollProgress);
      updateScrollProgress();

      // Mobile navigation: open/close and close after a section is selected.
      const menuToggle = $('#menuToggle');
      const mobileMenu = $('#mobileMenu');
      if (menuToggle && mobileMenu) menuToggle.addEventListener('click', () => {
        const open = mobileMenu.classList.toggle('open');
        menuToggle.setAttribute('aria-expanded', String(open));
        menuToggle.setAttribute('aria-label', open ? 'Close navigation menu' : 'Open navigation menu');
        menuToggle.textContent = open ? '×' : '☰';
      });
      $$('#mobileMenu a').forEach(link => link.addEventListener('click', () => {
        mobileMenu.classList.remove('open');
        menuToggle.setAttribute('aria-expanded', 'false');
        menuToggle.setAttribute('aria-label', 'Open navigation menu');
        menuToggle.textContent = '☰';
      }));

      // On tablets and phones the header links slide sideways: bring the current page's tab into view.
      const tabStrip = $('.site-header .nav-links');
      const currentTab = $('.site-header .nav-link.active');
      if (tabStrip && currentTab) {
        const offset = currentTab.getBoundingClientRect().left - tabStrip.getBoundingClientRect().left;
        if (tabStrip.scrollWidth > tabStrip.clientWidth && offset + currentTab.offsetWidth > tabStrip.clientWidth - 40) tabStrip.scrollLeft = offset - 24;
      }
      // Fade whichever edge of the tab row has more links beyond it.
      const updateTabFades = () => {
        if (!tabStrip) return;
        tabStrip.classList.toggle('more-left', tabStrip.scrollLeft > 4);
        tabStrip.classList.toggle('at-end', tabStrip.scrollLeft + tabStrip.clientWidth >= tabStrip.scrollWidth - 4);
      };
      if (tabStrip) {
        tabStrip.addEventListener('scroll', updateTabFades, { passive: true });
        window.addEventListener('resize', updateTabFades);
        updateTabFades();
      }

      // Client login: on Android, open the My Planner app (package com.ifa.now.app) when it is installed;
      // if it isn't, Chrome falls back to the website. Other devices open the website.
      if (/Android/i.test(navigator.userAgent)) {
        const loginUrl = 'https://my-planner.in/login';
        const appIntent = 'intent://my-planner.in/login#Intent;scheme=https;package=com.ifa.now.app;S.browser_fallback_url=' + encodeURIComponent(loginUrl) + ';end';
        $$('a[href="' + loginUrl + '"]').forEach(link => {
          link.href = appIntent;
          link.removeAttribute('target');
        });
      }

      // Service cards expand inline, without navigating away from the page.
      $$('.service-toggle').forEach(button => button.addEventListener('click', () => {
        const card = button.closest('.service-card');
        const open = card.classList.toggle('open');
        button.setAttribute('aria-expanded', String(open));
        button.innerHTML = open ? 'Show less <span>↗</span>' : 'Explore service <span>↗</span>';
      }));

      // Illustrative SIP calculator; not financial advice and no market forecast.
      if ($('#monthlyAmount')) {
      const amountInput = $('#monthlyAmount');
      const yearsRange = $('#yearsRange');
      const amountOutput = $('#amountOutput');
      const yearsOutput = $('#yearsOutput');
      const rateOutput = $('#rateOutput');
      const futureValue = $('#futureValue');
      const investedValue = $('#investedValue');
      const gainValue = $('#gainValue');
      const periodCopy = $('#periodCopy');
      const investedBar = $('#investedBar');
      const gainBar = $('#gainBar');
      let selectedRate = 12;
      const formatINR = value => '₹' + Math.round(value).toLocaleString('en-IN');
      function calculate() {
        const principal = Math.min(500000, Math.max(500, Number(amountInput.value) || 500));
        amountInput.value = principal;
        const years = Number(yearsRange.value);
        const months = years * 12;
        const monthlyRate = Math.pow(1 + selectedRate / 100, 1 / 12) - 1;
        const totalInvested = principal * months;
        const projected = monthlyRate === 0 ? totalInvested : principal * ((Math.pow(1 + monthlyRate, months) - 1) / monthlyRate) * (1 + monthlyRate);
        const gains = Math.max(0, projected - totalInvested);
        amountOutput.textContent = formatINR(principal);
        yearsOutput.textContent = years + (years === 1 ? ' year' : ' years');
        rateOutput.textContent = selectedRate + '%';
        futureValue.textContent = formatINR(projected);
        investedValue.textContent = formatINR(totalInvested);
        gainValue.textContent = formatINR(gains);
        periodCopy.textContent = years + (years === 1 ? ' year' : ' years');
        const total = Math.max(projected, 1);
        investedBar.style.width = Math.max(1, totalInvested / total * 100) + '%';
        gainBar.style.width = Math.max(0, gains / total * 100) + '%';
      }
      amountInput.addEventListener('input', calculate);
      yearsRange.addEventListener('input', calculate);
      $$('.scenario').forEach(button => button.addEventListener('click', () => {
        selectedRate = Number(button.dataset.rate);
        $$('.scenario').forEach(item => {
          const active = item === button;
          item.classList.toggle('active', active);
          item.setAttribute('aria-pressed', String(active));
        });
        calculate();
      }));
      calculate();
      }

      // Goal-priority tabs update the supporting copy and action in one place.
      const goalContent = {
        wealth: { icon: '↗', title: 'Make progress you can measure.', body: 'Put a clear purpose behind your investments. Define what you are working towards, then build a contribution and review rhythm around your time horizon and comfort with risk.', points: ['Clear priorities', 'Investment horizon', 'Regular reviews'] },
        retirement: { icon: '⌁', title: 'Make room for the life after work.', body: 'Estimate the lifestyle you want, consider future income needs and build a plan around the distance between where you are today and when you hope to retire.', points: ['Retirement timeline', 'Income needs', 'Progress checkpoints'] },
        family: { icon: '◇', title: 'Keep the people you love in the picture.', body: 'Bring family commitments, emergency needs and protection considerations into the same conversation as saving and investing.', points: ['Family priorities', 'Protection needs', 'Liquidity planning'] },
        portfolio: { icon: '⟳', title: 'Give existing investments a clearer role.', body: 'Take stock of what you own, why you own it and how it fits your present goals. A review can help identify decisions to investigate before making changes.', points: ['Holdings overview', 'Goal alignment', 'Review actions'] }
      };
      $$('.goal-tab').forEach(button => button.addEventListener('click', () => {
        const content = goalContent[button.dataset.goal];
        $$('.goal-tab').forEach(tab => {
          const active = tab === button;
          tab.classList.toggle('active', active);
          tab.setAttribute('aria-selected', String(active));
        });
        $('#goalIcon').textContent = content.icon;
        $('#goalTitle').textContent = content.title;
        $('#goalDescription').textContent = content.body;
        $('#goalPoints').replaceChildren(...content.points.map(point => {
          const chip = document.createElement('span'); chip.textContent = point; return chip;
        }));
      }));

      // Decorative chart toggle changes the curve shape; no user data is collected.
      const chartViews = [
        { line: 'M8 160 C50 158, 55 144, 93 145 S145 125, 174 130 S220 105, 249 108 S300 76, 328 79 S365 51, 412 22', point: [412,22] },
        { line: 'M8 160 C48 150, 65 155, 92 135 S142 143, 171 112 S220 129, 248 87 S300 95, 332 58 S378 43, 412 22', point: [412,22] }
      ];
      let chartIndex = 0;
      if ($('#changeView')) $('#changeView').addEventListener('click', () => {
        chartIndex = 1 - chartIndex;
        const curve = chartViews[chartIndex];
        $('#heroLine').setAttribute('d', curve.line);
        $('#heroArea').setAttribute('d', curve.line + ' L412 176 L8 176 Z');
        $('#heroPoint').setAttribute('cx', curve.point[0]);
        $('#heroPoint').setAttribute('cy', curve.point[1]);
        $('#changeView').textContent = chartIndex ? '↘' : '↗';
      });

      // Contact form: validates locally, then sends the enquiry to the One8 inbox through Web3Forms.
      // Paste the Web3Forms access key below (free at web3forms.com, created for contact@one8finserv.com).
      // While it is empty, or if sending fails, the form opens the visitor's email app instead.
      const FORM_ACCESS_KEY = '';
      const form = $('#contactForm');
      if (form) form.addEventListener('submit', event => {
        event.preventDefault();
        const name = $('#fullName').value.trim();
        const phone = $('#phone').value.replace(/[^0-9+]/g, '');
        const email = $('#email').value.trim();
        const phoneDigits = phone.replace(/\D/g, '');
        const emailValid = !email || /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
        const valid = name.length >= 2 && phoneDigits.length >= 10 && phoneDigits.length <= 15 && emailValid;
        $('#formError').style.display = valid ? 'none' : 'block';
        if (!valid) {
          $('#formMessage').style.display = 'none';
          (!name || name.length < 2 ? $('#fullName') : phoneDigits.length < 10 || phoneDigits.length > 15 ? $('#phone') : $('#email')).focus();
          return;
        }
        if (form.botcheck && form.botcheck.checked) return; // hidden field only bots fill in
        const interest = $('#interest').value || 'Not specified';
        const message = $('#message').value.trim() || 'No message provided.';
        const phoneText = $('#phone').value.trim();
        const showMessage = text => {
          $('#formMessage').textContent = text;
          $('#formMessage').style.display = 'block';
          $('#formMessage').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        };
        // Fallback: open the visitor's email app with the enquiry pre-filled.
        const openEmailApp = () => {
          const subject = encodeURIComponent('New inquiry from ' + name);
          const body = encodeURIComponent('Name: ' + name + '\nPhone: ' + phoneText + '\nEmail: ' + email + '\nTopic: ' + interest + '\n\nMessage:\n' + message);
          window.location.href = 'mailto:contact@one8finserv.com?cc=vedant@one8finserv.com&subject=' + subject + '&body=' + body;
          showMessage('Thanks — your email app should now open with your enquiry ready to send. If it doesn\'t, please email us at contact@one8finserv.com, call +91 84828 40502 or message us on WhatsApp.');
        };
        if (!FORM_ACCESS_KEY) { openEmailApp(); return; }
        const submit = $('.form-submit', form);
        submit.disabled = true;
        submit.firstChild.textContent = 'Sending… ';
        fetch('https://api.web3forms.com/submit', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
          body: JSON.stringify({
            access_key: FORM_ACCESS_KEY,
            subject: 'New website enquiry from ' + name,
            from_name: 'One8 Finserv website',
            replyto: email || undefined,
            Name: name, Phone: phoneText, Email: email || 'Not given', Topic: interest, Message: message
          })
        }).then(response => response.json()).then(result => {
          if (!result.success) throw new Error(result.message || 'Not sent');
          form.reset();
          showMessage('Thank you — we have received your enquiry and will get back to you soon.');
        }).catch(() => openEmailApp()).finally(() => {
          submit.disabled = false;
          submit.firstChild.textContent = 'Send an enquiry ';
        });
      });

      // Stage the actual copy as well as the larger cards and section blocks.
      const stagedTextSelectors = [
        '.section-heading .eyebrow', '.section-heading h2', '.section-heading > p',
        '.service-card .service-number', '.service-card .service-icon', '.service-card h3', '.service-card p', '.service-card .service-detail',
        '.calculator-controls h3', '.calculator-controls > p', '.control-block', '.calc-output-top', '.calc-output > div > p', '.bar-item',
        '.goal-tab', '.goal-icon', '.goal-display h3', '.goal-display p', '.goal-points', '.goal-cta',
        '.foundation-card .foundation-no', '.foundation-card .foundation-icon', '.foundation-card h3', '.foundation-card p', '.foundation-note',
        '.people-story-card h3', '.people-story-card p', '.people-promise h3', '.people-promise p',
        '.approach-intro .eyebrow', '.approach-intro h2', '.approach-intro p', '.step h3', '.step p',
        '.about-copy .eyebrow', '.about-copy h2', '.about-copy p', '.about-pills', '.about-feature > *',
        '.faq-layout h2', '.faq-layout > div:first-child p', '.faq-list summary', '.faq-answer',
        '.contact-info .eyebrow', '.contact-info h2', '.contact-info > p', '.contact-detail',
        '.contact-form h3', '.contact-form > p', '.form-field', '.form-submit'
      ].join(', ');
      const stagedText = $$(stagedTextSelectors);
      stagedText.forEach((item, index) => {
        item.classList.add('text-reveal');
        item.style.setProperty('--text-delay', `${(index % 5) * 55}ms`);
      });

      // Entrance treatment for blocks and individual text; content remains visible without motion support.
      if ('IntersectionObserver' in window && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        const observer = new IntersectionObserver(entries => {
          entries.forEach(entry => {
            if (entry.isIntersecting) { entry.target.classList.add('visible'); observer.unobserve(entry.target); }
          });
        }, { threshold: 0.12, rootMargin: '0px 0px -5% 0px' });
        $$('.reveal').forEach(item => observer.observe(item));
        const textObserver = new IntersectionObserver(entries => {
          entries.forEach(entry => {
            if (entry.isIntersecting) { entry.target.classList.add('visible'); textObserver.unobserve(entry.target); }
          });
        }, { threshold: 0.12, rootMargin: '0px 0px -4% 0px' });
        stagedText.forEach(item => textObserver.observe(item));
        const chapterObserver = new IntersectionObserver(entries => { entries.forEach(entry => { if (entry.isIntersecting) entry.target.classList.add('section-arrived'); }); }, { threshold: 0.08 });
        $$('main > section:not(.hero)').forEach(section => chapterObserver.observe(section));
      } else {
        $$('.reveal').forEach(item => item.classList.add('visible'));
        stagedText.forEach(item => item.classList.add('visible'));
        $$('main > section:not(.hero)').forEach(section => section.classList.add('section-arrived'));
      }
      // Highlight the current main section as visitors move through the page.
      if ('IntersectionObserver' in window) {
        const navLinks = $$('.nav-link');
        const navSections = $$('main section[id]').filter(section => navLinks.some(link => link.getAttribute('href') === '#' + section.id));
        const navObserver = new IntersectionObserver(entries => {
          entries.forEach(entry => {
            if (entry.isIntersecting) {
              navLinks.forEach(link => link.classList.toggle('active', link.getAttribute('href') === '#' + entry.target.id));
            }
          });
        }, { rootMargin: '-25% 0px -65% 0px' });
        navSections.forEach(section => navObserver.observe(section));
      }
      // Pace each story by scroll distance on larger screens; on compact layouts, follow the item nearest the viewport centre.
      const storyGroups = [
        { track: $('.difference-track'), panel: $('.difference-grid'), items: $$('.difference-card') },
        { track: $('.people-story-track'), panel: $('.people-story'), items: $$('.people-story-card') },
        { track: $('.approach-track'), panel: $('.approach-steps'), items: $$('.approach-steps .step') }
      ];
      const clamp = (value, min, max) => Math.min(max, Math.max(min, value));
      function updateStoryHighlights() {
        const compact = window.matchMedia('(max-width: 1000px)').matches;
        storyGroups.forEach(group => {
          if (!group.track || !group.panel || !group.items.length) return;
          let activeIndex = 0;
          if (compact) {
            const center = window.innerHeight / 2;
            let nearest = Infinity;
            group.items.forEach((item, index) => {
              const rect = item.getBoundingClientRect();
              const distance = Math.abs((rect.top + rect.bottom) / 2 - center);
              if (distance < nearest) { nearest = distance; activeIndex = index; }
            });
          } else {
            const trackTop = group.track.getBoundingClientRect().top + window.scrollY;
            const travel = Math.max(1, group.track.offsetHeight - group.panel.offsetHeight);
            const progress = clamp((window.scrollY - trackTop) / travel, 0, 0.999999);
            activeIndex = Math.floor(progress * group.items.length);
          }
          group.items.forEach((item, index) => item.classList.toggle('active', index === activeIndex));
        });
      }
      window.addEventListener('scroll', updateStoryHighlights, { passive: true });
      window.addEventListener('resize', updateStoryHighlights);
      updateStoryHighlights();
      $('#yearNow').textContent = String(new Date().getFullYear());
    })();