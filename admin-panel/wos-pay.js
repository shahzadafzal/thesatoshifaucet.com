// wos-pay.js — "Send to my phone" buttons on the admin page and the manual payout page. Talks to wos-pay.php.
// A button: <button class="wos-btn" data-claim-id="1" data-open="0|1"> with a .wos-status element in the same
// [data-wos-claim] element. Optional in there: .wos-claim-status (status text).
(function () {
  var script = document.currentScript;
  var ENDPOINT = script.getAttribute('data-endpoint');
  var CSRF = script.getAttribute('data-csrf');
  var POLL_MS = 4000;
  var GIVE_UP_MS = 8 * 60 * 1000;   // 5 minutes to approve, plus time for the wallet to pay
  var SEND = '📱 Send to my phone';

  function call(action, id) {
    var body = new URLSearchParams({ action: action, id: id, csrf: CSRF });
    return fetch(ENDPOINT, { method: 'POST', body: body, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .catch(function () { return { state: 'error', retry: true, message: 'No answer from the server.' }; });
  }

  function setup(btn) {
    var id = btn.getAttribute('data-claim-id');
    var card = btn.closest('[data-wos-claim]');
    var status = card.querySelector('.wos-status');
    var startedAt = 0;

    function show(kind, text) {
      status.className = 'wos-status wos-' + kind;
      status.textContent = text;
    }

    function ready(action, label) {
      btn.disabled = false;
      btn.textContent = label;
      btn.setAttribute('data-action', action);
    }

    function run(action) {
      btn.disabled = true;
      btn.textContent = action === 'send' ? 'Sending…' : 'Waiting for your phone…';
      call(action, id).then(function (r) { handle(action, r); });
    }

    function handle(action, r) {
      if (r.state === 'paid') {
        show('paid', '✓ ' + r.message);
        btn.textContent = 'Paid';
        card.classList.add('wos-done');
        card.classList.replace('processing', 'paid');   // row colour on the admin page
        var label = card.querySelector('.wos-claim-status');
        if (label) label.textContent = 'PAID';
        // Includes "Update" on the admin page: its boxes are out of date now and would overwrite the reference.
        card.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
      } else if (r.state === 'waiting' || (action === 'check' && r.retry)) {
        // A failed check doesn't mean the payment failed: keep asking.
        show('waiting', r.state === 'waiting' ? r.message : r.message + ' Still checking…');
        btn.textContent = 'Waiting for your phone…';
        if (Date.now() - startedAt > GIVE_UP_MS) {
          show('error', 'No result yet. Check your wallet history, then check again.');
          ready('check', 'Check again');
        } else {
          setTimeout(function () { run('check'); }, POLL_MS);
        }
      } else {
        show(r.state === 'ended' ? 'ended' : 'error', r.message);
        // After a failed check the request may still be open, so offer a check, not a new send.
        ready(r.state === 'error' && action === 'check' ? 'check' : 'send', r.state === 'error' && action === 'check' ? 'Check again' : SEND);
      }
    }

    btn.addEventListener('click', function () {
      startedAt = Date.now();
      run(btn.getAttribute('data-action') || 'send');
    });

    if (btn.getAttribute('data-open') === '1') {   // sent before this page was loaded
      startedAt = Date.now();
      show('waiting', 'Already sent to your phone. Checking…');
      run('check');
    }
  }

  document.querySelectorAll('.wos-btn').forEach(setup);
})();
