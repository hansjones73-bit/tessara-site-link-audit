/* Page builder link tools. */
/* global tslaTools */
(function () {
	"use strict";
	var cfg = window.tslaTools;
	if (!cfg) { return; }

	function send(container, params, done) {
		var status = container.querySelector(".tsla-tool-status");
		var buttons = container.querySelectorAll("button");
		var body = new URLSearchParams(params);
		status.textContent = cfg.text.working;
		buttons.forEach(function (b) { b.disabled = true; });
		fetch(cfg.ajaxUrl, {method: "POST", credentials: "same-origin", body: body})
			.then(function (r) {
				return r.json().then(function (data) {
					if (!r.ok || !data || !data.success) {
						var err = new Error("failed");
						err.text = data && data.data && data.data.text ? data.data.text : "";
						throw err;
					}
					return data.data;
				});
			})
			.then(done)
			.catch(function (err) { status.textContent = (err && err.text) || cfg.text.failed; })
			.finally(function () {
				buttons.forEach(function (b) { b.disabled = false; });
			});
	}

	document.addEventListener("click", function (event) {
		var target = event.target.closest("button");
		if (!target) { return; }
		if (target.classList.contains("tsla-elementor-scan")) {
			var el = target.closest(".tsla-elementor-tool");
			var list = el.querySelector(".tsla-tool-links");
			var es = el.querySelector(".tsla-tool-status");
			list.textContent = "";
			send(el, {
				action: "tsla_elementor_scan",
				nonce: cfg.elementor,
				post_id: el.querySelector(".tsla-tool-post").value
			}, function (data) {
				var links = data.links || [];
				es.textContent = links.length ? "" : cfg.text.none;
				links.forEach(function (url) {
					var li = document.createElement("li");
					li.textContent = url;
					list.appendChild(li);
				});
			});
			return;
		}
		var op = target.getAttribute("data-tsla-divi");
		if (op) {
			var box = target.closest(".tsla-divi-tool");
			var select = box.querySelector(".tsla-tool-post");
			var option = select.options[select.selectedIndex];
			if (!option) { return; }
			var params = {
				action: "tsla_divi_" + op,
				tsla_nonce: option.getAttribute("data-nonce-" + op.replace("_", "-")) || "",
				post_id: select.value
			};
			var oldUrl = box.querySelector(".tsla-divi-old").value;
			if (op === "replace_url") {
				params.old_url = oldUrl;
				params.new_url = box.querySelector(".tsla-divi-new").value;
			} else if (op === "unlink_url") {
				params.target_url = oldUrl;
			} else {
				params.backup_id = option.getAttribute("data-backup") || "";
			}
			send(box, params, function (data) {
				var st = box.querySelector(".tsla-tool-status");
				option.setAttribute("data-backup", data.backup_id || "");
				if (op === "replace_url") {
					st.textContent = cfg.text.replaced + " " + data.replaced;
				} else if (op === "unlink_url") {
					st.textContent = cfg.text.unlinked + " " + data.unlinked;
				} else {
					st.textContent = cfg.text.restored;
				}
			});
		}
	});
}());
