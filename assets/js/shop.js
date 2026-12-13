/* Panelr for WooCommerce — the plan boxes on a product sold with a plan */
(function () {
	'use strict';

	function setup(box) {
		var first = box.querySelector('[data-panelr-row]');
		if (!first) return;
		// The row as the page sent it: every service, every plan. Rows are made from it.
		var blank = first.cloneNode(true);
		var services = blank.querySelectorAll('[data-panelr-service] option').length - 1;

		function rows() {
			return Array.prototype.slice.call(box.querySelectorAll('[data-panelr-row]'));
		}

		// The plan box holds the chosen service's plans and nothing else.
		function fill(row) {
			var service = row.querySelector('[data-panelr-service]');
			var plan = row.querySelector('[data-panelr-plan]');
			var keep = plan.value;
			var group = service.value ? blank.querySelector('optgroup[data-service="' + service.value + '"]') : null;
			while (plan.options.length > 1) plan.remove(1);
			Array.prototype.slice.call(plan.querySelectorAll('optgroup')).forEach(function (g) { plan.removeChild(g); });
			if (group) {
				Array.prototype.slice.call(group.querySelectorAll('option')).forEach(function (o) { plan.appendChild(o.cloneNode(true)); });
			}
			plan.value = keep;
			if (plan.selectedIndex < 0) plan.selectedIndex = 0;
			plan.hidden = !group;
			plan.disabled = !group;
		}

		function refresh() {
			var taken = [];
			rows().forEach(function (row) {
				var value = row.querySelector('[data-panelr-service]').value;
				if (value) taken.push(value);
			});
			rows().forEach(function (row) {
				var service = row.querySelector('[data-panelr-service]');
				Array.prototype.forEach.call(service.options, function (o) {
					o.disabled = o.value !== '' && o.value !== service.value && taken.indexOf(o.value) !== -1;
				});
				fill(row);
			});
			var more = box.querySelector('.panelr-chooser__more');
			if (more) more.hidden = !(taken.length === rows().length && rows().length < services);
		}

		box.addEventListener('change', function (e) {
			if (e.target.hasAttribute('data-panelr-service')) refresh();
		});

		var button = box.querySelector('[data-panelr-more]');
		if (button) {
			button.addEventListener('click', function () {
				var row = blank.cloneNode(true);
				Array.prototype.forEach.call(row.querySelectorAll('select'), function (s) {
					s.selectedIndex = 0;
					s.removeAttribute('required');
				});
				var all = rows();
				all[all.length - 1].insertAdjacentElement('afterend', row);
				refresh();
			});
		}

		refresh();
	}

	Array.prototype.forEach.call(document.querySelectorAll('[data-panelr-chooser]'), setup);
})();
