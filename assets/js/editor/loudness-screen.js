/**
 * The loudness screen in the editor panel (docs/design/DESIGN-2026-09-pult.md):
 * dark glass, the short-term trace in amber, the target band in green, and
 * grease-pencil notes where the episode leaves the target.
 *
 * The note logic mirrors website/lib/audio/annotations.ts and the geometry
 * website/lib/audio/screen.ts (tested there and in
 * website/tests/plugin-screen.test.ts, which loads this file). The plugin has
 * no build step, so this is plain JS: a browser global and a CommonJS export.
 *
 * Everything is built with DOM APIs; measured values never pass through
 * innerHTML.
 */
(function (root) {
  "use strict";

  var SVG_NS = "http://www.w3.org/2000/svg";
  var WIDTH = 800;
  var HEIGHT = 240;

  // Screen range around the target, in LU.
  var HEADROOM_LU = 10;
  var FLOOR_LU = 14;

  // Note thresholds (same as the website).
  var LOUD_OVER_LU = 3;
  var LOUD_MIN_SECONDS = 3;
  var QUIET_UNDER_LU = 6;
  var QUIET_MIN_SECONDS = 5;
  var QUIET_FLOOR_LU = 20;
  var CLEAN_BAND_LU = 1.5;
  var CLEAN_MIN_SECONDS = 60;
  var GAP_WEIGHT = 10;
  var MAX_PROBLEM_NOTES = 3;

  var NOTE_MIN_LEFT = 0.03;
  // The editor sidebar is ~260px wide: notes may take half of it.
  var NOTE_MAX_LEFT = 0.5;
  var NOTE_MIN_TOP = 0.06;
  var NOTE_MAX_TOP = 0.78;
  var NOTE_CLEARANCE_X = 0.3;
  var NOTE_CLEARANCE_Y = 0.2;

  // Room around the glass for the glow, in viewBox units.
  var GLOW_MARGIN = 20;

  function clamp(value, min, max) {
    return Math.min(max, Math.max(min, value));
  }

  function roundLu(value) {
    return Math.round(value * 10) / 10;
  }

  /** Consecutive contour indices where distance(lufs) > 0, with the maximum. */
  function runs(contour, distance) {
    var found = [];
    var current = null;
    contour.forEach(function (lufs, index) {
      var over = distance(lufs);
      if (over > 0) {
        if (current) {
          current.end = index + 1;
          current.worst = Math.max(current.worst, over);
        } else {
          current = { start: index, end: index + 1, worst: over };
        }
        return;
      }
      if (current) found.push(current);
      current = null;
    });
    if (current) found.push(current);
    return found;
  }

  function score(note) {
    var seconds = note.endSeconds - note.startSeconds;
    return note.kind === "gap" ? seconds * GAP_WEIGHT : seconds * note.deltaLu;
  }

  /**
   * The few remarks worth writing on the glass: at most three problems (too
   * loud, too quiet, gap), plus praise for a long clean stretch.
   *
   * @param {number[]} contour short-term LUFS, one value per `step` seconds
   * @param {{start:number,end:number}[]} silence dead-air segments in seconds
   * @param {{lufs:number}} target
   * @param {number} step seconds between contour values
   */
  function annotate(contour, silence, target, step) {
    if (!contour.length) return [];
    var toNote = function (kind, run, deltaLu) {
      return {
        kind: kind,
        startSeconds: run.start * step,
        endSeconds: run.end * step,
        deltaLu: roundLu(deltaLu),
      };
    };
    var minRun = function (seconds) {
      return Math.max(1, Math.ceil(seconds / step));
    };

    var loud = runs(contour, function (lufs) {
      return lufs - (target.lufs + LOUD_OVER_LU);
    })
      .filter(function (run) { return run.end - run.start >= minRun(LOUD_MIN_SECONDS); })
      .map(function (run) { return toNote("loud", run, run.worst + LOUD_OVER_LU); });

    var quiet = runs(contour, function (lufs) {
      if (!isFinite(lufs) || lufs < target.lufs - QUIET_FLOOR_LU) return 0;
      return target.lufs - QUIET_UNDER_LU - lufs;
    })
      .filter(function (run) { return run.end - run.start >= minRun(QUIET_MIN_SECONDS); })
      .map(function (run) { return toNote("quiet", run, run.worst + QUIET_UNDER_LU); });

    var gaps = silence.map(function (segment) {
      return {
        kind: "gap",
        startSeconds: Math.round(segment.start),
        endSeconds: Math.round(segment.end),
        deltaLu: 0,
      };
    });

    var problems = loud.concat(quiet, gaps)
      .sort(function (a, b) { return score(b) - score(a); })
      .slice(0, MAX_PROBLEM_NOTES);

    var clean = runs(contour, function (lufs) {
      return Math.abs(lufs - target.lufs) <= CLEAN_BAND_LU ? 1 : 0;
    }).sort(function (a, b) { return (b.end - b.start) - (a.end - a.start); })[0];

    var notes = problems.slice();
    if (clean && (problems.length === 0 || (clean.end - clean.start) * step >= CLEAN_MIN_SECONDS)) {
      notes.push(toNote("clean", clean, 0));
    }
    return notes.sort(function (a, b) { return a.startSeconds - b.startSeconds; });
  }

  function scaleFor(target) {
    return { top: target.lufs + HEADROOM_LU, bottom: target.lufs - FLOOR_LU };
  }

  function yFor(lufs, scale) {
    var clamped = isFinite(lufs) ? clamp(lufs, scale.bottom, scale.top) : scale.bottom;
    return ((scale.top - clamped) / (scale.top - scale.bottom)) * HEIGHT;
  }

  function xFor(seconds, duration) {
    return duration > 0 ? Math.min(WIDTH, (seconds / duration) * WIDTH) : 0;
  }

  function tracePoints(contour, duration, scale, step) {
    return contour.map(function (lufs, index) {
      return xFor((index + 0.5) * step, duration).toFixed(1) + "," + yFor(lufs, scale).toFixed(1);
    }).join(" ");
  }

  function loopPath(cx, cy, rx, ry) {
    var p = function (x, y) {
      return (cx + rx * x).toFixed(1) + " " + (cy + ry * y).toFixed(1);
    };
    return [
      "M " + p(0.7, -0.95),
      "C " + p(0.1, -1.25) + ", " + p(-1.05, -0.8) + ", " + p(-1, 0),
      "C " + p(-0.95, 0.95) + ", " + p(0.6, 1.15) + ", " + p(1.02, 0.1),
      "C " + p(1.15, -0.6) + ", " + p(0.5, -1.1) + ", " + p(-0.2, -1.05),
    ].join(" ");
  }

  function underlinePath(x1, x2, y) {
    var third = (x2 - x1) / 3;
    return "M " + x1.toFixed(1) + " " + y.toFixed(1) +
      " C " + (x1 + third).toFixed(1) + " " + (y + 6).toFixed(1) +
      ", " + (x1 + 2 * third).toFixed(1) + " " + (y - 5).toFixed(1) +
      ", " + x2.toFixed(1) + " " + (y + 3).toFixed(1);
  }

  /** Mark (loop or underline) and text anchor for each note, kept apart. */
  function placeNotes(notes, duration, contour, scale, step) {
    var placed = [];
    notes.forEach(function (note) {
      var x1 = xFor(note.startSeconds, duration);
      var x2 = Math.max(x1 + 8, xFor(note.endSeconds, duration));
      var cx = (x1 + x2) / 2;
      var from = Math.floor(note.startSeconds / step);
      var to = Math.max(from + 1, Math.ceil(note.endSeconds / step));
      var run = contour.slice(from, to);
      var mark = "";
      var anchorY;

      if (note.kind === "loud") {
        anchorY = yFor(Math.max.apply(null, run), scale);
        // Keep the whole loop on the glass even when the peak sits at the top.
        var loopRy = 30;
        mark = loopPath(cx, clamp(anchorY, loopRy + 6, HEIGHT - loopRy - 6), Math.max(36, (x2 - x1) / 2 + 16), loopRy);
      } else if (note.kind === "clean") {
        anchorY = yFor(scale.top - HEADROOM_LU, scale) - 34;
      } else {
        anchorY = note.kind === "gap" ? HEIGHT - 26 : yFor(Math.min.apply(null, run), scale) + 12;
        mark = underlinePath(x1 - 10, x2 + 10, anchorY);
      }

      var ratio = anchorY / HEIGHT;
      var top = note.kind === "clean" ? ratio
        : note.kind === "gap" ? ratio - 0.22
        : ratio > 0.5 ? ratio - 0.34 : ratio + 0.12;
      var left = note.kind === "clean" ? x1 / WIDTH + 0.02 : cx / WIDTH + 0.03;
      var candidate = {
        note: note,
        mark: mark,
        left: clamp(left, NOTE_MIN_LEFT, NOTE_MAX_LEFT),
        top: clamp(top, NOTE_MIN_TOP, NOTE_MAX_TOP),
      };
      var collides = function (value) {
        return placed.some(function (other) {
          return Math.abs(other.left - candidate.left) < NOTE_CLEARANCE_X &&
            Math.abs(other.top - value) < NOTE_CLEARANCE_Y;
        });
      };
      while (collides(candidate.top) && candidate.top < NOTE_MAX_TOP) {
        candidate.top += NOTE_CLEARANCE_Y;
      }
      candidate.top = clamp(candidate.top, NOTE_MIN_TOP, NOTE_MAX_TOP);
      placed.push(candidate);
    });
    return placed;
  }

  function formatTime(seconds) {
    var total = Math.max(0, Math.round(seconds));
    var mins = Math.floor(total / 60);
    var secs = total % 60;
    return mins + ":" + (secs < 10 ? "0" : "") + secs;
  }

  function fill(template, values) {
    return String(template).replace(/\{(\w+)\}/g, function (match, key) {
      return Object.prototype.hasOwnProperty.call(values, key) ? values[key] : match;
    });
  }

  function noteText(note, labels) {
    return fill(labels.notes[note.kind] || "", {
      time: formatTime(note.startSeconds),
      delta: note.deltaLu.toFixed(1),
      seconds: String(Math.round(note.endSeconds - note.startSeconds)),
    });
  }

  /**
   * Normalise the stored history ({timestamp, short_term_lufs}) and dead-air
   * details ({start, end}) into what the screen draws.
   */
  function fromHistory(history, deadAir, durationSeconds) {
    var points = Array.isArray(history) ? history : [];
    var contour = points.map(function (point) {
      var raw = point && (point.short_term_lufs !== undefined ? point.short_term_lufs : point.lufs);
      // null/"" would become 0 LUFS, a spike to the top where it is silent.
      if (raw === null || raw === undefined || raw === "") return -Infinity;
      var value = Number(raw);
      return isFinite(value) ? value : -Infinity;
    });
    var step = points.length > 1
      ? Math.max(1, Number(points[1].timestamp) - Number(points[0].timestamp)) || 3
      : 3;
    var silence = (Array.isArray(deadAir) ? deadAir : []).map(function (item) {
      var start = Number(item && item.start);
      var end = Number(item && item.end);
      if (!isFinite(end) && item && isFinite(Number(item.duration))) end = start + Number(item.duration);
      return { start: start, end: end };
    }).filter(function (segment) {
      return isFinite(segment.start) && isFinite(segment.end) && segment.end > segment.start;
    });
    var duration = Number(durationSeconds) > 0 ? Number(durationSeconds) : contour.length * step;
    return { contour: contour, silence: silence, step: step, duration: duration };
  }

  function svg(name, attrs) {
    var el = document.createElementNS(SVG_NS, name);
    Object.keys(attrs).forEach(function (key) { el.setAttribute(key, attrs[key]); });
    return el;
  }

  function html(name, className, text) {
    var el = document.createElement(name);
    if (className) el.className = className;
    if (text !== undefined) el.textContent = text;
    return el;
  }

  var instance = 0;

  /**
   * Draw the screen into `container`. Returns false (and hides it) when there
   * is no history to draw.
   *
   * `options.compact` is the overview's channel strip: trace and band only,
   * one note (the worst problem, or the praise), no captions.
   *
   * `options.draw` is for a result that has just come in: the pencil circles
   * and writes the notes one after another (admin-audiolinter.css; with
   * reduced motion they simply appear). Stored results are shown at once.
   */
  function render(container, data, target, labels, options) {
    var compact = Boolean(options && options.compact);
    var draw = Boolean(options && options.draw);
    var view = fromHistory(data.history, data.deadAir, data.duration);
    while (container.firstChild) container.removeChild(container.firstChild);
    if (view.contour.length < 2) {
      container.hidden = true;
      return false;
    }
    container.hidden = false;
    container.classList.toggle("audiolinter-screen--draw", draw);
    instance += 1;
    var id = "al-screen-" + instance;
    var scale = scaleFor(target);
    var notes = annotate(view.contour, view.silence, target, view.step);
    if (compact) {
      var problems = notes.filter(function (note) { return note.kind !== "clean"; });
      notes = problems.length
        ? [problems.sort(function (a, b) { return score(b) - score(a); })[0]]
        : notes.slice(0, 1);
    }
    var placed = placeNotes(notes, view.duration, view.contour, scale, view.step);
    var bandTop = yFor(target.lufs + target.toleranceLu * 2, scale);
    var bandBottom = yFor(target.lufs - target.toleranceLu * 2, scale);

    var summary = fill(labels.summary, { duration: formatTime(view.duration), count: String(notes.length) });
    var chart = svg("svg", {
      class: "audiolinter-screen__svg",
      viewBox: "0 0 " + WIDTH + " " + HEIGHT,
      preserveAspectRatio: "none",
      role: "img",
      "aria-label": summary,
    });
    var defs = svg("defs", {});
    // In screen units, not the shape's box: a flat trace has a box of zero
    // height, and a filter region relative to it would cut the trace away.
    var glow = svg("filter", {
      id: id + "-glow",
      filterUnits: "userSpaceOnUse",
      x: String(-GLOW_MARGIN),
      y: String(-GLOW_MARGIN),
      width: String(WIDTH + 2 * GLOW_MARGIN),
      height: String(HEIGHT + 2 * GLOW_MARGIN),
    });
    glow.appendChild(svg("feGaussianBlur", { stdDeviation: "3", result: "blur" }));
    var merge = svg("feMerge", {});
    merge.appendChild(svg("feMergeNode", { in: "blur" }));
    merge.appendChild(svg("feMergeNode", { in: "SourceGraphic" }));
    glow.appendChild(merge);
    var wax = svg("filter", { id: id + "-wax", x: "-10%", y: "-10%", width: "120%", height: "120%" });
    wax.appendChild(svg("feTurbulence", { type: "fractalNoise", baseFrequency: "0.9", numOctaves: "2", result: "noise" }));
    wax.appendChild(svg("feDisplacementMap", { in: "SourceGraphic", in2: "noise", scale: "3" }));
    defs.appendChild(glow);
    defs.appendChild(wax);
    chart.appendChild(defs);
    chart.appendChild(svg("rect", {
      class: "audiolinter-screen__band", x: "0", y: bandTop.toFixed(1),
      width: String(WIDTH), height: Math.max(2, bandBottom - bandTop).toFixed(1),
    }));
    chart.appendChild(svg("polyline", {
      class: "audiolinter-screen__trace",
      points: tracePoints(view.contour, view.duration, scale, view.step),
      filter: "url(#" + id + "-glow)",
    }));
    placed.forEach(function (item, index) {
      if (item.mark) {
        var stroke = svg("path", {
          class: "audiolinter-screen__stroke",
          d: item.mark,
          pathLength: "1",
          filter: "url(#" + id + "-wax)",
        });
        stroke.style.setProperty("--al-note-index", String(index));
        chart.appendChild(stroke);
      }
    });
    container.appendChild(chart);
    if (!compact) {
      container.appendChild(html("span", "audiolinter-screen__label", labels.caption));
      container.appendChild(html("span", "audiolinter-screen__band-label", fill(labels.targetBand, { lufs: String(target.lufs) })));
    }

    placed.forEach(function (item, index) {
      var text = html("span", "audiolinter-screen__note" + (item.note.kind === "clean" ? " is-ok" : ""), noteText(item.note, labels));
      text.style.left = (item.left * 100).toFixed(1) + "%";
      text.style.top = (item.top * 100).toFixed(1) + "%";
      text.style.setProperty("--al-note-tilt", (index % 2 === 0 ? -3 : 2) + "deg");
      text.style.setProperty("--al-note-index", String(index));
      text.setAttribute("aria-hidden", "true");
      container.appendChild(text);
    });

    var list = html("ul", "screen-reader-text");
    notes.forEach(function (note) { list.appendChild(html("li", "", noteText(note, labels))); });
    container.appendChild(list);
    return true;
  }

  var api = {
    annotate: annotate,
    placeNotes: placeNotes,
    fromHistory: fromHistory,
    yFor: yFor,
    scaleFor: scaleFor,
    render: render,
    MAX_PROBLEM_NOTES: MAX_PROBLEM_NOTES,
  };

  if (typeof module !== "undefined" && module.exports) {
    module.exports = api;
  } else {
    root.AudioLinterScreen = api;
  }
})(typeof window !== "undefined" ? window : this);
