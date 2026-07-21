(function () {
  const supportData = window.AudioLinterSupportData || {};
  const dialog = document.getElementById("audiolinterSupportDialog");

  if (!dialog) {
    return;
  }

  const summaryField = document.getElementById("audiolinterSupportSummary");
  const categoryField = document.getElementById("audiolinterSupportCategory");
  const contextField = document.getElementById("audiolinterSupportContext");
  const copyButton = document.getElementById("audiolinterCopySupportContext");
  const statusEl = document.getElementById("audiolinterSupportStatus");
  const supportLink = document.getElementById("audiolinterOpenSupportLink");

  if (
    !summaryField ||
    !categoryField ||
    !contextField ||
    !copyButton ||
    !statusEl ||
    !supportLink
  ) {
    return;
  }

  const closeDialog = () => {
    dialog.hidden = true;
    document.body.classList.remove("audiolinter-support-dialog-open");
    statusEl.textContent = "";
  };

  const buildContext = (source) => {
    const details = [
      `Source: ${source || "unknown"}`,
      `Category: ${String(categoryField.value || "bug")}`,
      `Page: ${document.title || "unknown"}`,
      `URL: ${window.location.href}`,
      `Plugin version: ${String(supportData.pluginVersion || "unknown")}`,
      `User agent: ${window.navigator.userAgent}`,
      "",
      "What happened:",
      summaryField.value.trim(),
    ];

    return details.join("\n");
  };

  const openDialog = (source) => {
    contextField.value = buildContext(source);
    dialog.hidden = false;
    document.body.classList.add("audiolinter-support-dialog-open");
    summaryField.focus();
    summaryField.setSelectionRange(summaryField.value.length, summaryField.value.length);
  };

  document.querySelectorAll("[data-audiolinter-report-trigger]").forEach((trigger) => {
    trigger.addEventListener("click", () => {
      openDialog(trigger.getAttribute("data-audiolinter-report-trigger") || "unknown");
    });
  });

  summaryField.addEventListener("input", () => {
    const activeSource =
      document.activeElement?.getAttribute?.("data-audiolinter-report-trigger") || "manual";
    contextField.value = buildContext(activeSource);
  });

  categoryField.addEventListener("change", () => {
    contextField.value = buildContext("manual");
  });

  dialog.querySelectorAll("[data-audiolinter-support-close]").forEach((closeTrigger) => {
    closeTrigger.addEventListener("click", closeDialog);
  });

  document.addEventListener("keydown", (event) => {
    if (event.key === "Escape" && !dialog.hidden) {
      closeDialog();
    }
  });

  copyButton.addEventListener("click", async () => {
    contextField.value = buildContext("manual");

    try {
      await window.navigator.clipboard.writeText(contextField.value);
      statusEl.textContent = "Details copied. You can now paste them into your support report.";
    } catch (_error) {
      contextField.focus();
      contextField.select();
      statusEl.textContent = "Copy failed automatically. The details are selected for manual copy.";
    }
  });

  supportLink.addEventListener("click", () => {
    contextField.value = buildContext("manual");
  });
})();
