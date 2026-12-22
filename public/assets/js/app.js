/*
 * Progressive enhancement only: every page works without this file. It is
 * served from the store's own origin because the Content-Security-Policy
 * forbids inline script.
 */
(function () {
  'use strict';

  document.documentElement.classList.add('js');

  var demo = document.querySelector('[data-last-unit]');
  if (demo) {
    var raceForm = demo.querySelector('form');
    var stock = demo.querySelector('[data-stock]');
    var status = demo.querySelector('[role="status"]');
    var restock = demo.querySelector('[data-restock]');
    var buttons = Array.from(demo.querySelectorAll('[data-buy]'));
    var raceId;
    var completed = new Set();

    async function post(url) {
      var response = await fetch(url, { method: 'POST', body: new FormData(raceForm) });
      if (!response.ok) {
        var messages = {
          404: 'This race has expired. Restock to try again.',
          419: 'Your session expired. Reload the page to try again.',
          429: 'The demo limit is reached. Wait a minute and try again.'
        };
        throw new Error(messages[response.status] || 'Checkout is unavailable. Try again.');
      }
      return response.json();
    }

    async function startRace() {
      var race = await post(raceForm.action);
      raceId = race.id;
      completed.clear();
      stock.textContent = race.stock;
      demo.querySelectorAll('[data-result]').forEach(function (row) {
        row.cells[1].textContent = 'Waiting to buy';
        row.cells[2].textContent = '—';
      });
    }

    async function buy(buyer) {
      var result = await post(raceForm.action + '/' + raceId + '/' + buyer);
      var row = demo.querySelector('[data-result="' + buyer + '"]');
      row.cells[1].textContent = result.message;
      row.cells[2].textContent = result.stock;
      stock.textContent = result.stock;
      completed.add(buyer);
      return 'Buyer ' + buyer.toUpperCase() + ': ' + result.message;
    }

    async function run(action) {
      var controls = buttons.concat(restock);
      controls.forEach(function (button) { button.setAttribute('aria-disabled', 'true'); });
      status.textContent = '';
      try {
        var fresh = !raceId || action === 'restock';
        if (fresh) {
          await startRace();
        }
        if (action === 'restock') {
          status.textContent = 'Restocked.';
          return;
        }
        var buyers = action === 'both' ? ['a', 'b'] : [action];
        var results = await Promise.allSettled(buyers.filter(function (buyer) {
          return !completed.has(buyer);
        }).map(buy));
        status.textContent = results.map(function (result) {
          return result.status === 'fulfilled' ? result.value : result.reason.message;
        }).join(' ');
      } catch (error) {
        status.textContent = error.message;
      } finally {
        controls.forEach(function (button) {
          var buyer = button.dataset.buy;
          var done = buyer === 'both' ? completed.size > 0 : completed.has(buyer);
          button.setAttribute('aria-disabled', String(done));
        });
      }
    }

    buttons.forEach(function (button) {
      button.hidden = false;
      button.addEventListener('click', function (event) {
        event.preventDefault();
        if (button.getAttribute('aria-disabled') !== 'true') {
          run(button.dataset.buy);
        }
      });
    });
    restock.hidden = false;
    restock.addEventListener('click', function () {
      if (restock.getAttribute('aria-disabled') !== 'true') {
        run('restock');
      }
    });
    raceForm.addEventListener('submit', function (event) { event.preventDefault(); });
  }

  // Mobile navigation.
  var toggle = document.querySelector('.nav-toggle');
  var nav = document.getElementById('site-nav');
  if (toggle && nav) {
    toggle.addEventListener('click', function () {
      var open = toggle.getAttribute('aria-expanded') === 'true';
      toggle.setAttribute('aria-expanded', String(!open));
      nav.classList.toggle('is-open', !open);
    });
  }

  // <form data-confirm="..."> asks before submitting a destructive action.
  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (form instanceof HTMLFormElement && form.dataset.confirm && !window.confirm(form.dataset.confirm)) {
      event.preventDefault();
    }
  });

  // Controls marked data-autosubmit submit their form on change, so filters
  // and cart quantities need no separate button with JS enabled. Never put it
  // on a <select>: arrow keys change a select's value, so keyboard users
  // could not move past the first option.
  document.querySelectorAll('[data-autosubmit]').forEach(function (control) {
    control.addEventListener('change', function () {
      if (control.form) {
        control.form.requestSubmit();
      }
    });
  });

  // Live price on the product page. The server recalculates on add-to-cart
  // and again at checkout; this is display only.
  var priceForm = document.querySelector('[data-price-form]');
  if (priceForm) {
    var output = priceForm.querySelector('[data-price-output]');
    var base = Number(priceForm.getAttribute('data-base-price')) || 0;
    var money = new Intl.NumberFormat('en-CA', { style: 'currency', currency: 'CAD' });
    var update = function () {
      var cents = base;
      priceForm.querySelectorAll('input[type="radio"]:checked').forEach(function (radio) {
        cents += Number(radio.getAttribute('data-extra')) || 0;
      });
      if (output) {
        output.textContent = money.format(cents / 100);
      }
    };
    priceForm.addEventListener('change', update);
    update();
  }

  // Dismissible flash messages.
  document.querySelectorAll('[data-dismiss]').forEach(function (button) {
    button.addEventListener('click', function () {
      var alert = button.closest('.alert');
      if (alert) {
        alert.remove();
      }
    });
  });
})();
