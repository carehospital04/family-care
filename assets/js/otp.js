// The "Enter your code" page: reads the SMS where the phone offers it (Android Chrome), signs in when the sixth digit
// is in, and counts down the code's time and the wait for a new one. Without JavaScript the plain form does it all.
(function () {
  var input = document.querySelector('[data-otp]');
  if (!input) return;
  var form = input.form;
  var sent = false;
  var last = '';

  function check() {
    var code = input.value.replace(/\D+/g, '').slice(0, 6);
    if (code.length === 6 && code !== last && !sent) {
      last = code;
      sent = true;
      if (form.requestSubmit) form.requestSubmit(); else form.submit();
    }
  }
  input.addEventListener('input', check);
  window.addEventListener('pageshow', function (e) { if (e.persisted) sent = false; });

  if ('OTPCredential' in window && navigator.credentials) {
    var stop = new AbortController();
    form.addEventListener('submit', function () { stop.abort(); });
    navigator.credentials.get({ otp: { transport: ['sms'] }, signal: stop.signal })
      .then(function (c) { if (c && c.code) { input.value = c.code; check(); } })
      .catch(function () { /* the patient said no, or typed the code */ });
  }

  var time = document.querySelector('[data-otp-time]');
  var again = document.querySelector('[data-otp-resend]');
  var label = again.textContent;
  var start = Date.now();
  var left = Number(time.getAttribute('data-otp-time'));
  var wait = Number(again.getAttribute('data-otp-resend'));
  function tick() {
    var gone = Math.floor((Date.now() - start) / 1000);
    var l = Math.max(0, left - gone);
    var w = Math.max(0, wait - gone);
    time.textContent = l > 0
      ? time.getAttribute('data-text').replace('{time}', Math.floor(l / 60) + ':' + ('0' + l % 60).slice(-2))
      : time.getAttribute('data-over');
    if (w > 0) { again.disabled = true; again.textContent = again.getAttribute('data-text').replace('{n}', w); }
    else if (again.disabled) { again.disabled = false; again.textContent = label; }
    if (l === 0 && w === 0) clearInterval(timer);
  }
  var timer = setInterval(tick, 1000);
  tick();
})();
