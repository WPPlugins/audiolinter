/**
 * Plan and quota on the admin screens, the browser half of UsageView
 * (includes/admin/class-audiolinter-usage-view.php): the plan and usage cards
 * on the overview and the stat chips in the editor panel, refreshed from the
 * /account/usage snapshot without re-rendering the page.
 *
 * Shared by admin-audiolinter.js (editor) and admin-audiolinter-dashboard.js
 * (overview), which used to carry a copy each. Tested in
 * website/tests/plugin-usage-view.test.ts.
 *
 * Plain JS without a build step: a browser global and a CommonJS export.
 */
(function (root) {
  "use strict";

  // Share of today's quota already used, 0…1, for the LED meter. Mirrors
  // UsageView::usageLevel().
  function usageLevel(used, capacity) {
    if (!(capacity > 0)) {
      return 0;
    }
    return Math.max(0, Math.min(1, used / capacity));
  }

  function buildCardState(snapshot, cardType) {
    const resetAtRaw = typeof snapshot?.reset_at === "string" ? snapshot.reset_at : "";
    const resetDate = resetAtRaw ? new Date(resetAtRaw) : null;
    const resetLabel =
      resetDate && !Number.isNaN(resetDate.getTime())
        ? `Resets at ${resetDate.toLocaleString()}.`
        : "Resets daily.";

    if (cardType === "plan") {
      const tier = String(snapshot?.tier || "free").toLowerCase();
      const planLabels = {
        free: "Free plan",
        pro: "Pro plan",
        enterprise: "Enterprise plan",
      };

      return {
        value: planLabels[tier] || "Free plan",
        meta: String(snapshot?.site_url || "Connected to your current WordPress site."),
        detail: resetLabel,
      };
    }

    const entry = snapshot && typeof snapshot === "object" ? snapshot[cardType] : null;
    if (!entry || typeof entry !== "object") {
      return {
        value: "Not available",
        meta: "Usage data could not be loaded right now.",
        detail: resetLabel,
      };
    }

    if (entry.unlimited) {
      return {
        value: "Unlimited",
        meta: "No daily cap is enforced for this action.",
        detail: resetLabel,
      };
    }

    const used = Number(entry.used ?? 0);
    const limit = Number(entry.limit ?? 0);
    const bonusUnits = Number(entry.bonus_units ?? 0);
    const remaining = Number(entry.remaining ?? 0);

    if (bonusUnits > 0) {
      return {
        value: `${remaining} available / ${limit} base`,
        meta: `${bonusUnits} bonus granted today, ${used} used`,
        detail: resetLabel,
        level: usageLevel(used, limit + bonusUnits),
      };
    }

    return {
      value: `${used} / ${limit} used`,
      meta: `${remaining} remaining today`,
      detail: resetLabel,
      level: usageLevel(used, limit),
    };
  }

  // Overview cards ([data-account-usage-card]): text and LED meter level.
  function updateCards(snapshot, scope) {
    (scope || document).querySelectorAll("[data-account-usage-card]").forEach((card) => {
      const cardType = String(card.getAttribute("data-account-usage-card") || "").trim();
      if (!cardType) {
        return;
      }

      const nextState = buildCardState(snapshot, cardType);
      const valueNode = card.querySelector("[data-account-usage-value]");
      const metaNode = card.querySelector("[data-account-usage-meta]");
      const detailNode = card.querySelector("[data-account-usage-detail]");

      if (valueNode) {
        valueNode.textContent = nextState.value;
      }
      if (metaNode) {
        metaNode.textContent = nextState.meta;
      }
      if (detailNode) {
        detailNode.textContent = nextState.detail;
      }
      const meterNode = card.querySelector("[data-account-usage-meter]");
      if (meterNode) {
        meterNode.style.setProperty("--al-level", String(nextState.level || 0));
      }
    });
  }

  // Stat chip colour from remaining/limit (mirrors UsageView::statColorClass):
  // >=50% left = green, 20-50% = orange, <20% = red.
  function statChipColorClass(remaining, limit) {
    if (!limit || limit <= 0) {
      return "is-ok";
    }
    const ratio = remaining / limit;
    if (ratio < 0.2) {
      return "is-bad";
    }
    if (ratio < 0.5) {
      return "is-warn";
    }
    return "is-ok";
  }

  // Patch one editor stat chip in place (number, colour, tooltip): no DOM
  // teardown, no flash.
  function applyStatChip(action, entry, unitLabel, scope) {
    const node = (scope || document).querySelector(
      `.audiolinter-stat[data-al-stat="${action}"]`
    );
    if (!node || !entry || typeof entry !== "object") {
      return;
    }
    const numNode = node.querySelector(".audiolinter-stat__n");
    node.classList.remove("is-ok", "is-warn", "is-bad");

    if (entry.unlimited) {
      if (numNode) {
        numNode.textContent = "∞";
      }
      node.classList.add("is-ok");
      const unlimitedTip = `Unlimited ${unitLabel.toLowerCase()} today`;
      node.setAttribute("data-tip", unlimitedTip);
      node.setAttribute("aria-label", unlimitedTip);
      return;
    }

    const remaining = Number(entry.remaining ?? 0);
    const limit = Number(entry.limit ?? 0);
    if (numNode) {
      numNode.textContent = String(remaining);
    }
    node.classList.add(statChipColorClass(remaining, limit));
    const tip = `${remaining} of ${limit} ${unitLabel.toLowerCase()} left today`;
    node.setAttribute("data-tip", tip);
    node.setAttribute("aria-label", tip);
    node.setAttribute("data-remaining", String(remaining));
    node.setAttribute("data-limit", String(limit));
  }

  // Editor stat chips: plan label plus analyses/fixes counts and colours.
  function updateStatChips(snapshot, scope) {
    if (!snapshot || typeof snapshot !== "object") {
      return;
    }
    const planNode = (scope || document).querySelector(
      '.audiolinter-stat[data-al-stat="plan"]'
    );
    if (planNode) {
      const tier = String(snapshot.tier || "free").toLowerCase();
      planNode.textContent =
        tier === "pro" ? "Pro" : tier === "enterprise" ? "Enterprise" : "Free";
    }
    applyStatChip("analysis", snapshot.analysis, "Analyses", scope);
    applyStatChip("fix", snapshot.fix, "Fixes", scope);
  }

  const api = {
    usageLevel,
    buildCardState,
    updateCards,
    statChipColorClass,
    applyStatChip,
    updateStatChips,
  };

  if (typeof module !== "undefined" && module.exports) {
    module.exports = api;
  } else {
    root.AudioLinterUsageView = api;
  }
})(typeof window !== "undefined" ? window : this);
