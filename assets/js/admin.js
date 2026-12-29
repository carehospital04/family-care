// Admin and doctor portal menu. Without JavaScript the Menu link opens the sheet through #admin-menu:target
// (admin/_layout.php, portal/_layout.php). Here it becomes a toggle: below 1024px it opens the sheet, on wider
// screens it folds the left menu away; aria-expanded follows what is shown, Escape closes the sheet.
document.addEventListener('DOMContentLoaded', function () {
  var menu = document.getElementById('admin-menu');
  var btn = document.querySelector('a.menu-btn[href="#admin-menu"]');
  if (!menu || !btn) return;
  var body = document.body;
  var shown = function () { return getComputedStyle(menu).display !== 'none'; };
  var sync = function () { btn.setAttribute('aria-expanded', shown() ? 'true' : 'false'); };
  var toggle = function (e) { if (e) e.preventDefault(); body.classList.toggle('menu-toggled'); sync(); };

  var wide = function () { return matchMedia('(min-width: 64rem)').matches; };
  // Loaded with #admin-menu in the URL (Menu link followed before the script ran): :target keeps the sheet open and
  // replaceState does not re-evaluate it, so navigate to an empty fragment first, then drop the '#'. The sheet then
  // starts closed and the Menu button toggles it from here.
  if (location.hash === '#admin-menu') {
    location.replace(location.pathname + location.search + '#');
    history.replaceState(null, '', location.pathname + location.search);
  }
  btn.setAttribute('role', 'button');
  btn.addEventListener('click', toggle);
  btn.addEventListener('keydown', function (e) { if (e.key === ' ') toggle(e); });
  // Phones: Menu in the bottom bar opens the same sheet, which sits under the top bar, so go up to it
  var tab = document.querySelector('.tabbar__menu');
  if (tab) {
    tab.setAttribute('role', 'button');
    tab.addEventListener('click', function (e) {
      toggle(e);
      tab.setAttribute('aria-expanded', btn.getAttribute('aria-expanded'));
      if (body.classList.contains('menu-toggled')) { scrollTo(0, 0); var first = menu.querySelector('a'); if (first) first.focus({ preventScroll: true }); }
    });
  }
  menu.querySelector('.menu-close').addEventListener('click', function (e) { if (body.classList.contains('menu-toggled')) toggle(e); btn.focus(); });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && body.classList.contains('menu-toggled') && !wide()) { toggle(e); btn.focus(); }
  });
  addEventListener('resize', sync);
  sync();
});

// Show / hide password: every password box gets a button that switches it to plain text and back. It is a toggle
// (aria-pressed) whose label stays "Show password"; it runs on all admin and portal pages, sign-in and setup included.
document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('input[type="password"]').forEach(function (input) {
    var wrap = document.createElement('span');
    wrap.className = 'pw';
    input.parentNode.insertBefore(wrap, input);
    wrap.appendChild(input);
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'pw__btn';
    btn.textContent = 'Show';
    btn.setAttribute('aria-label', 'Show password');
    btn.setAttribute('aria-pressed', 'false');
    btn.addEventListener('click', function (e) {
      e.preventDefault();
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.textContent = show ? 'Hide' : 'Show';
      btn.setAttribute('aria-pressed', show ? 'true' : 'false');
      input.focus();
    });
    wrap.appendChild(btn);
    // Never leave a password visible in a form that is sent (browsers may save text fields in autofill)
    if (input.form) input.form.addEventListener('submit', function () {
      input.type = 'password'; btn.textContent = 'Show'; btn.setAttribute('aria-pressed', 'false');
    });
  });
});

// Front desk booking: the extra-session time shows (and is needed) only when an extra session is picked
document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('select[data-extra-session]').forEach(function (select) {
    var box = select.form && select.form.querySelector('.extra-time');
    if (!box) return;
    var input = box.querySelector('input');
    function sync() {
      var extra = select.value.indexOf('new:') === 0;
      box.hidden = !extra;
      input.required = extra;
    }
    select.addEventListener('change', sync);
    sync();
  });
});

// Front desk booking: show the picked doctor's usual fee under the Doctor fee box
document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('select[data-extra-session]').forEach(function (select) {
    var note = select.form && select.form.querySelector('[data-usual-fee]');
    if (!note) return;
    function sync() {
      var opt = select.options[select.selectedIndex];
      var fee = opt ? parseFloat(opt.getAttribute('data-fee') || '') : NaN;
      note.textContent = isNaN(fee) ? '' : fee > 0 ? ' (Rs. ' + fee.toLocaleString('en-US') + ')' : ' (not set for this doctor)';
    }
    select.addEventListener('change', sync);
    sync();
  });
});

// Front desk booking: a new date lists that day's sessions at once and keeps everything already typed. Booking is off
// until the list is the one for the date shown. Without JavaScript, or when loading fails, "Show sessions" does it.
document.addEventListener('DOMContentLoaded', function () {
  var day = document.querySelector('input[data-book-day]');
  var form = day && document.querySelector('form.desk-form');
  if (!form || !window.fetch) return;
  var hidden = form.querySelector('input[type="hidden"][name="date"]');
  var select = form.querySelector('select[data-extra-session]');
  var book = form.querySelector('button.btn--red');
  var showBtn = document.querySelector('button[form="book-day"]');
  var asked = 0;
  showBtn.parentNode.hidden = true;
  function load() {
    var mine = ++asked;
    if (day.value === hidden.value) { book.disabled = false; return; }
    book.disabled = true;
    if (!day.checkValidity()) return;   // still typing the date
    var url = new URL(day.form.action);
    url.search = new URLSearchParams(new FormData(day.form));
    fetch(url, { credentials: 'same-origin' }).then(function (r) { if (!r.ok) throw r.status; return r.text(); }).then(function (html) {
      if (mine !== asked) return;
      var page = new DOMParser().parseFromString(html, 'text/html');
      var next = page.querySelector('form.desk-form');
      if (next.querySelector('input[type="hidden"][name="date"]').value !== day.value) throw 'date';
      hidden.value = day.value;
      var list = next.querySelector('select[data-extra-session]');
      select.replaceChildren.apply(select, Array.from(list.children));
      form.elements.extra_time.value = next.elements.extra_time.value;
      var none = form.querySelector('[data-no-sessions]'), nextNone = next.querySelector('[data-no-sessions]');
      none.innerHTML = nextNone.innerHTML;
      none.hidden = nextNone.hidden;
      select.dispatchEvent(new Event('change'));
      book.disabled = false;
    }).catch(function () { if (mine === asked) showBtn.parentNode.hidden = false; });
  }
  day.addEventListener('change', load);
  addEventListener('pageshow', load);
});

// A box with a mistake inside a folded group: open the group, so the browser can show what is wrong
document.addEventListener('invalid', function (e) {
  var fold = e.target.closest('details:not([open])');
  if (fold) fold.open = true;
}, true);

// One tap, one save: a second tap on a form that is already sending (a slow phone network) is ignored, so a booking,
// invoice or payment is never made twice. The tapped button says "Please wait…". Forms whose confirm() was answered
// Cancel are not sending. Leaving the page and coming back (back button) makes the forms usable again.
document.addEventListener('submit', function (e) {
  var form = e.target;
  // getAttribute: a field named "method" or "target" (the payment form has one) hides form.method and form.target
  if (e.defaultPrevented || (form.getAttribute('method') || '').toLowerCase() !== 'post' || form.getAttribute('target') === '_blank') return;
  if (form.dataset.sending) { e.preventDefault(); return; }
  form.dataset.sending = '1';
  form.setAttribute('aria-busy', 'true');
  var b = e.submitter;
  if (b && b.tagName === 'BUTTON') { b.dataset.label = b.textContent; b.textContent = 'Please wait…'; }
  setTimeout(function () { unlock(form); }, 15000);   // no answer for a long time: let them try again
});
function unlock(form) {
  delete form.dataset.sending;
  form.removeAttribute('aria-busy');
  form.querySelectorAll('button[data-label]').forEach(function (b) { b.textContent = b.dataset.label; delete b.dataset.label; });
}
addEventListener('pageshow', function () { document.querySelectorAll('form[data-sending]').forEach(unlock); });
