/* dawa4u: log in with mobile number + OTP. Works with the boxes made by d4u_otp_box() in inc/otp.php. */
(function () {
  'use strict';
  var isApp = document.documentElement.classList.contains('d4u-app');

  function digits(v) { return String(v || '').replace(/\D/g, ''); }
  function phone10(v) { return digits(v).slice(-10); }

  function post(url, data, nonce) {
    var h = { 'Content-Type': 'application/json' };
    if (nonce) h['X-WP-Nonce'] = nonce;
    return fetch(url, { method: 'POST', credentials: 'same-origin', headers: h, body: JSON.stringify(data) })
      .then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (j) { j._ok = r.ok; return j; });
      });
  }

  function setup(box) {
    var q = function (s) { return box.querySelector(s); };
    var s1 = q('.d4u-otp__s1'), s2 = q('.d4u-otp__s2'), msg = q('.d4u-otp__msg');
    var phoneIn = q('[name=d4u_mobile]'), codeIn = q('[name=d4u_code]'), to = q('.d4u-otp__to'), again = q('.d4u-otp__again');
    var nonce = box.getAttribute('data-nonce') || '', redirect = box.getAttribute('data-redirect') || '';
    var phone = '', timer = null, busy = false;

    // "Website only": inside the dawa4u apps the box is not used; show the usual log-in.
    if (isApp && box.classList.contains('d4u-otp--web')) {
      var w = box.closest('.d4u-login');
      if (w) w.classList.remove('is-otp');
      return;
    }

    function say(text, bad) {
      msg.textContent = text || '';
      msg.className = 'd4u-otp__msg' + (text ? (bad ? ' is-bad' : ' is-ok') : '');
    }
    function wait(form, on) {
      busy = on;
      var b = form.querySelector('.d4u-otp__go');
      if (b) { b.disabled = on; b.classList.toggle('is-busy', on); }
    }
    function countdown(sec) {
      clearInterval(timer);
      var left = Math.max(1, sec | 0);
      again.disabled = true;
      again.textContent = 'Send again in ' + left + 's';
      timer = setInterval(function () {
        left -= 1;
        if (left <= 0) { clearInterval(timer); again.disabled = false; again.textContent = 'Send the code again'; }
        else again.textContent = 'Send again in ' + left + 's';
      }, 1000);
    }
    function fail(j) {
      say((j && j.message) || 'Something went wrong. Please try again.', true);
    }

    function send() {
      if (busy) return;
      var p = phone10(phoneIn.value);
      if (!/^[6-9]\d{9}$/.test(p)) { say('Enter your 10-digit mobile number.', true); phoneIn.focus(); return; }
      wait(s1, true);
      say('Sending the code…');
      post(box.getAttribute('data-send'), { phone: p }, nonce).then(function (j) {
        wait(s1, false);
        if (!j._ok) {
          fail(j);
          if (j.data && j.data.wait && phone === p) countdown(j.data.wait);
          return;
        }
        phone = p;
        to.textContent = '+91 ' + p.slice(0, 5) + ' ' + p.slice(5);
        s1.hidden = true; s2.hidden = false;
        codeIn.value = '';
        codeIn.focus();
        say(j.message);
        countdown(j.wait || 30);
      }).catch(function () { wait(s1, false); say('No internet connection. Please try again.', true); });
    }

    function verify() {
      if (busy) return;
      var c = digits(codeIn.value);
      if (c.length !== 6) { say('Enter the 6-digit code from the SMS.', true); codeIn.focus(); return; }
      wait(s2, true);
      say('Checking…');
      post(box.getAttribute('data-verify'), { phone: phone, code: c, redirect: redirect || location.href }, nonce).then(function (j) {
        if (!j._ok) {
          wait(s2, false);
          fail(j);
          codeIn.select();
          if (j.data && j.data.status === 410) { codeIn.value = ''; again.disabled = false; again.textContent = 'Send a new code'; clearInterval(timer); }
          return;
        }
        say(j.message);
        if (j.reload || !j.redirect) location.reload();
        else location.href = j.redirect;
      }).catch(function () { wait(s2, false); say('No internet connection. Please try again.', true); });
    }

    s1.addEventListener('submit', function (e) { e.preventDefault(); send(); });
    s2.addEventListener('submit', function (e) { e.preventDefault(); verify(); });
    again.addEventListener('click', function () { phoneIn.value = phone; send(); });
    q('.d4u-otp__change').addEventListener('click', function () {
      clearInterval(timer);
      s2.hidden = true; s1.hidden = false; say('');
      phoneIn.focus();
    });
    phoneIn.addEventListener('input', function () { // keep only digits, allow "+91" / leading 0 when pasted
      var d = digits(phoneIn.value);
      if (d.length > 10 && (d.indexOf('91') === 0 || d.charAt(0) === '0')) d = d.slice(-10);
      phoneIn.value = d.slice(0, 10);
    });
    codeIn.addEventListener('input', function () {
      codeIn.value = digits(codeIn.value).slice(0, 6);
      if (codeIn.value.length === 6) verify(); // log in as soon as the code is typed or filled from the SMS
    });

    var wrap = box.closest('.d4u-login');
    if (wrap) {
      var em = q('.d4u-otp__email'), ph = q('.d4u-otp__phone');
      if (em) em.addEventListener('click', function () {
        wrap.classList.remove('is-otp');
        var f = wrap.querySelector('.d4u-login__email input[type=text], .d4u-login__email input[type=email]');
        if (f) f.focus();
      });
      if (ph) ph.addEventListener('click', function () { wrap.classList.add('is-otp'); phoneIn.focus(); });
    }
  }

  function init() { Array.prototype.forEach.call(document.querySelectorAll('.d4u-otp'), setup); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
