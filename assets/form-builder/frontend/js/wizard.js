document.addEventListener("DOMContentLoaded", () => {
	const wizardForms = document.querySelectorAll(".cjw-wizard-form");

	function getFieldValue(form, fieldPath, relativeTo = null) {
		// Inside repeater rows: the own row first, then the rows around it.
		for (
			let row = relativeTo?.closest(".cjw-repeater-row");
			row;
			row = row.parentElement.closest(".cjw-repeater-row")
		) {
			const inputs = Array.from(row.querySelectorAll("input, select, textarea"));
			const named = (suffix) =>
				inputs.filter((input) =>
					(input.getAttribute("name") || "").endsWith(suffix),
				);

			const group = named(`[${fieldPath}][]`);
			if (group.length > 0) {
				return group.filter((box) => box.checked).map((box) => box.value);
			}

			const [first, ...others] = named(`[${fieldPath}]`);
			if (!first) {
				continue;
			}
			if (first.type === "checkbox") {
				return first.checked ? first.value || "1" : "";
			}
			if (first.type === "radio") {
				return [first, ...others].find((radio) => radio.checked)?.value ?? "";
			}
			return first.value;
		}

		// "kinderen.0.voornaam" is named cjw_field_kinderen[0][voornaam].
		const [head, ...rest] = fieldPath.split(".");
		const directName = `cjw_field_${head}${rest.map((part) => `[${part}]`).join("")}`;
		let fields = form.querySelectorAll(`[name="${CSS.escape(directName)}"]`);

		if (fields.length === 0) {
			fields = form.querySelectorAll(
				`[name="${CSS.escape(`${directName}[]`)}"]`,
			);
		}

		if (fields.length === 0) {
			return null;
		}

		const firstField = fields[0];
		if (firstField.type === "radio") {
			const checkedField = Array.from(fields).find((field) => field.checked);
			return checkedField ? checkedField.value : "";
		}

		if (firstField.type === "checkbox") {
			if (fields.length > 1) {
				return Array.from(fields)
					.filter((field) => field.checked)
					.map((field) => field.value || "1");
			}

			return firstField.checked ? firstField.value || "1" : "";
		}

		return firstField.value ?? "";
	}

	function matchesCondition(actualValue, operator, expectedValue) {
		if (Array.isArray(actualValue)) {
			const normalizedExpected = String(expectedValue ?? "")
				.trim()
				.toLowerCase();
			const normalizedValues = actualValue.map((value) =>
				String(value ?? "")
					.trim()
					.toLowerCase(),
			);

			switch (operator) {
				case "not_equals":
					return !normalizedValues.includes(normalizedExpected);
				case "contains":
					return normalizedValues.includes(normalizedExpected);
				case "not_contains":
					return !normalizedValues.includes(normalizedExpected);
				case "empty":
					return normalizedValues.length === 0;
				case "not_empty":
					return normalizedValues.length > 0;
				default:
					return normalizedValues.includes(normalizedExpected);
			}
		}

		const normalizedActual = String(actualValue ?? "")
			.trim()
			.toLowerCase();
		const normalizedExpected = String(expectedValue ?? "")
			.trim()
			.toLowerCase();

		switch (operator) {
			case "not_equals":
				return normalizedActual !== normalizedExpected;
			case "contains":
				return normalizedActual.includes(normalizedExpected);
			case "not_contains":
				return !normalizedActual.includes(normalizedExpected);
			case "empty":
				return normalizedActual === "";
			case "not_empty":
				return normalizedActual !== "";
			default:
				return normalizedActual === normalizedExpected;
		}
	}

	function updateConditionalFields(form) {
		form.querySelectorAll("[data-condition-field]").forEach((element) => {
			const field = element.getAttribute("data-condition-field") || "";
			const operator =
				element.getAttribute("data-condition-operator") || "equals";
			const expectedValue = element.getAttribute("data-condition-value") || "";
			const actualValue = getFieldValue(form, field, element);

			// Not on this step: the server has the answer and already decided.
			if (actualValue === null) {
				return;
			}

			element.style.display = matchesCondition(
				actualValue,
				operator,
				expectedValue,
			)
				? ""
				: "none";
		});

		// After all of them: a field inside a hidden block stays optional.
		form.querySelectorAll("input, select, textarea").forEach((input) => {
			if (input.type === "hidden") {
				return;
			}

			let hidden = false;
			for (let node = input; node && node !== form; node = node.parentElement) {
				hidden ||= node.style.display === "none";
			}

			if (!hidden) {
				if (input.dataset.wasRequired === "1") {
					input.required = true;
				}
				return;
			}

			if (input.required) {
				input.dataset.wasRequired = "1";
			}
			input.required = false;
		});
	}

	// Rows of this group only, not of a group nested inside one of them.
	function ownRows(container) {
		return Array.from(
			container.querySelectorAll(
				":scope > .cjw-repeater-items > .cjw-repeater-row",
			),
		);
	}

	function reindexRepeater(container) {
		// Only the row number of this group changes, so option ids stay unique.
		const name = `${container.dataset.name}[`;
		const path = container.id.replace(/^repeater-/, "");
		const prefixes = {
			name: [name],
			"data-name": [name],
			id: [`cjw_field_${path}_`, `repeater-${path}_`],
			for: [`cjw_field_${path}_`],
			"aria-describedby": [`cjw_field_${path}_`],
		};

		ownRows(container).forEach((row, index) => {
			Object.entries(prefixes).forEach(([attribute, starts]) => {
				row.querySelectorAll(`[${attribute}]`).forEach((element) => {
					const value = element.getAttribute(attribute);
					const prefix = starts.find((start) => value.startsWith(start));
					if (prefix) {
						element.setAttribute(
							attribute,
							prefix + value.slice(prefix.length).replace(/^\d+/, index),
						);
					}
				});
			});
		});
	}

	function wireRepeaterButtons(form) {
		// Delegated, so the button in a copied row works too.
		form.addEventListener("click", (event) => {
			const button = event.target.closest(".cjw-add-repeater-row");
			if (!button) {
				return;
			}

			event.preventDefault();
			const container = button.closest(".cjw-repeater-container");
				const itemsContainer = container.querySelector(
					":scope > .cjw-repeater-items",
				);
				const maxEntries =
					parseInt(container.getAttribute("data-max-entries"), 10) || 0;
				const rows = ownRows(container);

				if (maxEntries > 0 && rows.length >= maxEntries) {
					alert(`Maximaal ${maxEntries} toegestaan.`);
					button.style.display = "none";
					return;
				}

				const lastRow = rows[rows.length - 1];
				if (!lastRow) {
					return;
				}

				const newRow = lastRow.cloneNode(true);
				newRow.querySelectorAll("input, select, textarea").forEach((input) => {
					if (input.type === "checkbox" || input.type === "radio") {
						input.checked = false;
					} else {
						input.value = "";
					}
				});

				// A repeating group inside it starts with a single row again.
				newRow.querySelectorAll(".cjw-repeater-container").forEach((nested) => {
					ownRows(nested).slice(1).forEach((row) => {
						row.remove();
					});
					nested.querySelector(":scope > .cjw-add-repeater-row").style.display =
						"";
				});

				// A new row starts without the copied row's complaints.
				newRow.querySelectorAll(".cjw-error").forEach((error) => {
					error.remove();
				});
				newRow.querySelectorAll(".cjw-has-error").forEach((field) => {
					field.classList.remove("cjw-has-error");
				});
				newRow
					.querySelectorAll("[aria-invalid], [aria-describedby]")
					.forEach((element) => {
						element.removeAttribute("aria-invalid");
						element.removeAttribute("aria-describedby");
					});

				itemsContainer.appendChild(newRow);
				reindexRepeater(container);
				updateConditionalFields(form);

				if (maxEntries > 0 && ownRows(container).length >= maxEntries) {
					button.style.display = "none";
				}
		});

		form.addEventListener("click", (event) => {
			const removeButton = event.target.closest(".cjw-remove-repeater-row");
			if (!removeButton) {
				return;
			}

			const row = removeButton.closest(".cjw-repeater-row");
			const container = row?.closest(".cjw-repeater-container");
			if (!row || !container) {
				return;
			}

			if (ownRows(container).length <= 1) {
				alert("Je moet minimaal één item invullen.");
				return;
			}

			row.remove();
			reindexRepeater(container);

			const addButton = container.querySelector(
				":scope > .cjw-add-repeater-row",
			);
			const maxEntries =
				parseInt(container.getAttribute("data-max-entries"), 10) || 0;
			if (
				addButton &&
				(maxEntries === 0 ||
					ownRows(container).length < maxEntries)
			) {
				addButton.style.display = "inline-block";
			}

			updateConditionalFields(form);
		});
	}

	// Read out, and scrolled to, after a step that did not pass.
	document.querySelector(".cjw-error-summary")?.focus();

	wizardForms.forEach((form) => {
		form
			.querySelectorAll("input[required], select[required], textarea[required]")
			.forEach((input) => {
				input.dataset.wasRequired = "1";
			});

		wireRepeaterButtons(form);

		// One send per page load. The button stays enabled, or its name and
		// value would be left out of the request.
		form.addEventListener("submit", (event) => {
			if (form.dataset.sending) {
				event.preventDefault();
			}
			form.dataset.sending = "1";
		});

		// Coming back with the browser's Back button may restore the flag.
		window.addEventListener("pageshow", () => {
			delete form.dataset.sending;
		});

		form.addEventListener("change", () => {
			updateConditionalFields(form);
		});

		form.addEventListener("input", () => {
			updateConditionalFields(form);
		});

		updateConditionalFields(form);
	});
});
