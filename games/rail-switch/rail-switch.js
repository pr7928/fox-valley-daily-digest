/* Fox Valley Daily Digest — Rail Switch
   Deterministic simulation engine + architectural SVG diorama renderer + controls */
(function (root) {
  "use strict";

  var DIR_DELTA = {
    N: { dr: -1, dc: 0 },
    E: { dr: 0, dc: 1 },
    S: { dr: 1, dc: 0 },
    W: { dr: 0, dc: -1 }
  };
  var OPPOSITE = { N: "S", S: "N", E: "W", W: "E" };
  var DIR_ORDER = ["N", "E", "S", "W"];
  var ALL_SHAPES = [
    ["W", "E"],
    ["N", "S"],
    ["N", "E"],
    ["E", "S"],
    ["S", "W"],
    ["W", "N"]
  ];
  var MAX_TICKS = 60;
  var STORAGE_KEY = "fvdd_rail_switch_v1";

  function cellKey(r, c) {
    return r + "," + c;
  }

  function normPair(a, b) {
    return DIR_ORDER.indexOf(a) < DIR_ORDER.indexOf(b) ? [a, b] : [b, a];
  }

  function samePair(p1, p2) {
    if (!p1 || !p2) return false;
    var a = normPair(p1[0], p1[1]);
    var b = normPair(p2[0], p2[1]);
    return a[0] === b[0] && a[1] === b[1];
  }

  function dirBetween(r1, c1, r2, c2) {
    if (r2 === r1 - 1 && c2 === c1) return "N";
    if (r2 === r1 + 1 && c2 === c1) return "S";
    if (r2 === r1 && c2 === c1 + 1) return "E";
    if (r2 === r1 && c2 === c1 - 1) return "W";
    return null;
  }

  /* =========================================================================
     PURE DETERMINISTIC SIMULATION ENGINE (100% parity with verify_rail_levels.py)
     ========================================================================= */
  function simulateLevel(level, playerTracksList, switchOverrides) {
    var rows = level.rows;
    var cols = level.cols;
    var depot = level.depot;
    var overrides = switchOverrides || {};

    var obstacles = {};
    (level.obstacles || []).forEach(function (o) {
      obstacles[cellKey(o.r, o.c)] = o.kind;
    });

    var carStarts = {};
    level.cars.forEach(function (c) {
      carStarts[cellKey(c.r, c.c)] = c.id;
    });

    var grid = {};
    (level.fixedTracks || []).forEach(function (ft) {
      var k = cellKey(ft.r, ft.c);
      var copy = Object.assign({}, ft);
      if (copy.conns) copy.conns = copy.conns.slice();
      if (copy.type === "switch" && Object.prototype.hasOwnProperty.call(overrides, k)) {
        copy.active = overrides[k];
      }
      grid[k] = copy;
    });

    for (var p = 0; p < (playerTracksList || []).length; p++) {
      var pt = playerTracksList[p];
      var pk = cellKey(pt.r, pt.c);
      if (obstacles[pk] || carStarts[pk] || (pt.r === depot.r && pt.c === depot.c) || grid[pk]) {
        return {
          status: "INVALID_PLACEMENT",
          tick: 0,
          reason: "Track overlaps a fixed tile.",
          failure: { r: pt.r, c: pt.c },
          frames: []
        };
      }
      grid[pk] = {
        r: pt.r,
        c: pt.c,
        type: pt.type || "track",
        conns: pt.conns.slice()
      };
    }

    var cars = level.cars.map(function (c) {
      return {
        id: c.id,
        r: c.r,
        c: c.c,
        inDir: null,
        outDir: c.dir,
        coupled: false
      };
    });

    var totalCars = cars.length;
    var expectedNext = 1;
    var arrivals = {};
    var frames = [];

    function snapshotSwitches() {
      var s = {};
      Object.keys(grid).forEach(function (k) {
        if (grid[k].type === "switch") s[k] = grid[k].active;
      });
      return s;
    }

    for (var tick = 1; tick <= MAX_TICKS; tick++) {
      var moves = [];
      var switchesHit = {};
      var switchesBefore = snapshotSwitches();

      for (var i = 0; i < cars.length; i++) {
        var car = cars[i];
        if (car.coupled) continue;

        var d = DIR_DELTA[car.outDir];
        var nr = car.r + d.dr;
        var nc = car.c + d.dc;
        var inDir = OPPOSITE[car.outDir];

        if (nr < 0 || nr >= rows || nc < 0 || nc >= cols) {
          return {
            status: "DERAIL",
            tick: tick,
            reason: "Car " + car.id + " ran off the edge of the yard.",
            failure: { r: car.r, c: car.c },
            frames: frames
          };
        }

        if (nr === depot.r && nc === depot.c) {
          if (inDir !== depot.entryDir) {
            return {
              status: "DERAIL",
              tick: tick,
              reason: "Car " + car.id + " approached the depot from the wrong side.",
              failure: { r: nr, c: nc },
              frames: frames
            };
          }
          moves.push({
            car: car,
            fromR: car.r,
            fromC: car.c,
            fromInDir: car.inDir,
            fromOutDir: car.outDir,
            toR: nr,
            toC: nc,
            toInDir: inDir,
            nextOutDir: null,
            arrived: true
          });
          continue;
        }

        var cell = grid[cellKey(nr, nc)];
        if (!cell) {
          return {
            status: "DERAIL",
            tick: tick,
            reason: "Car " + car.id + " reached the end of the track.",
            failure: { r: nr, c: nc },
            frames: frames
          };
        }

        var nextOut = null;
        if (cell.type === "track") {
          if (inDir === cell.conns[0]) nextOut = cell.conns[1];
          else if (inDir === cell.conns[1]) nextOut = cell.conns[0];
          else {
            return {
              status: "DERAIL",
              tick: tick,
              reason: "Car " + car.id + " met an unconnected rail.",
              failure: { r: nr, c: nc },
              frames: frames
            };
          }
        } else if (cell.type === "cross") {
          nextOut = OPPOSITE[inDir];
        } else if (cell.type === "switch") {
          if (inDir === cell.stem) {
            nextOut = cell.active === 0 ? cell.branchA : cell.branchB;
          } else if (inDir === cell.branchA || inDir === cell.branchB) {
            nextOut = cell.stem;
          } else {
            return {
              status: "DERAIL",
              tick: tick,
              reason: "Car " + car.id + " hit the side of a brass switch.",
              failure: { r: nr, c: nc },
              frames: frames
            };
          }
          if (cell.autoFlip) {
            switchesHit[cellKey(nr, nc)] = true;
          }
        }

        moves.push({
          car: car,
          fromR: car.r,
          fromC: car.c,
          fromInDir: car.inDir,
          fromOutDir: car.outDir,
          toR: nr,
          toC: nc,
          toInDir: inDir,
          nextOutDir: nextOut,
          arrived: false
        });
      }

      // Check head-on edge swaps
      for (var a = 0; a < moves.length; a++) {
        for (var b = a + 1; b < moves.length; b++) {
          if (
            moves[a].fromR === moves[b].toR &&
            moves[a].fromC === moves[b].toC &&
            moves[a].toR === moves[b].fromR &&
            moves[a].toC === moves[b].fromC
          ) {
            return {
              status: "COLLISION",
              tick: tick,
              reason: "Car " + moves[a].car.id + " and Car " + moves[b].car.id + " collided head-on.",
              failure: { r: moves[a].toR, c: moves[a].toC },
              frames: frames
            };
          }
        }
      }

      // Check same-cell collisions
      var destMap = {};
      for (var m = 0; m < moves.length; m++) {
        var mv = moves[m];
        var dk = cellKey(mv.toR, mv.toC);
        if (destMap[dk]) {
          var isDep = mv.toR === depot.r && mv.toC === depot.c;
          return {
            status: "COLLISION",
            tick: tick,
            reason: isDep
              ? "Car " + destMap[dk].car.id + " and Car " + mv.car.id + " reached the depot on the same beat — stagger their routes."
              : "Car " + destMap[dk].car.id + " and Car " + mv.car.id + " collided at the junction.",
            failure: { r: mv.toR, c: mv.toC },
            frames: frames
          };
        }
        destMap[dk] = mv;
      }

      // Apply moves & check arrival order
      var coupledThisTick = [];
      for (var k = 0; k < moves.length; k++) {
        var step = moves[k];
        step.car.r = step.toR;
        step.car.c = step.toC;
        step.car.inDir = step.toInDir;
        if (step.arrived) {
          if (step.car.id !== expectedNext) {
            // Still record frame so user sees the car arrive out of order
            frames.push({
              tick: tick,
              moves: moves.map(stripCarRef),
              switchesBefore: switchesBefore,
              switchesAfter: switchesBefore,
              coupledIds: Object.keys(arrivals).map(Number)
            });
            return {
              status: "WRONG_ORDER",
              tick: tick,
              reason: "Car " + step.car.id + " reached the depot before Car " + expectedNext + " — give Car " + step.car.id + " a longer loop or flip a switch.",
              failure: { r: depot.r, c: depot.c },
              frames: frames
            };
          }
          step.car.coupled = true;
          arrivals[step.car.id] = tick;
          coupledThisTick.push(step.car.id);
          expectedNext += 1;
        } else {
          step.car.outDir = step.nextOutDir;
        }
      }

      // Auto-flip switches after tick resolves
      Object.keys(switchesHit).forEach(function (sk) {
        grid[sk].active = 1 - grid[sk].active;
      });

      frames.push({
        tick: tick,
        moves: moves.map(stripCarRef),
        switchesBefore: switchesBefore,
        switchesAfter: snapshotSwitches(),
        coupledIds: Object.keys(arrivals).map(Number),
        coupledThisTick: coupledThisTick
      });

      if (expectedNext > totalCars) {
        return {
          status: "WIN",
          ticks: tick,
          arrivals: arrivals,
          frames: frames
        };
      }
    }

    return {
      status: "TIMEOUT",
      tick: MAX_TICKS,
      reason: "A car is looping endlessly — connect its line to the depot.",
      failure: { r: cars[0].r, c: cars[0].c },
      frames: frames
    };
  }

  function stripCarRef(m) {
    return {
      id: m.car.id,
      fromR: m.fromR,
      fromC: m.fromC,
      fromInDir: m.fromInDir,
      fromOutDir: m.fromOutDir,
      toR: m.toR,
      toC: m.toC,
      toInDir: m.toInDir,
      nextOutDir: m.nextOutDir,
      arrived: m.arrived
    };
  }

  // Export simulation engine for Node cross-verification
  if (typeof module !== "undefined" && module.exports) {
    module.exports = { simulateLevel: simulateLevel };
    return;
  }

  /* =========================================================================
     BROWSER APPLICATION
     ========================================================================= */
  var LEVELS = root.RAIL_SWITCH_LEVELS || [];
  if (!LEVELS.length) return;

  var CELL = 100;
  var PAD = 18;
  var TICK_MS = 340;
  var SVG_NS = "http://www.w3.org/2000/svg";

  // State
  var state = {
    levelIndex: 0,
    activeTier: "riverfront",
    isDailyMode: false,
    dailyDateStr: "",
    dailyLevelIndex: 0,
    tool: "auto", // "auto" | "erase"
    selectedPiece: null, // null or ["W","E"] etc.
    playerTracks: {}, // key -> { r, c, type: "track", conns: [d1, d2] }
    switchOverrides: {}, // key -> 0 | 1
    undoStack: [],
    redoStack: [],
    hint: null, // { type: "track"|"switch", r, c, conns?, active? }
    failure: null, // { r, c }
    running: false,
    stepping: false,
    simResult: null,
    stepIndex: 0,
    animRaf: null,
    animStartMs: 0,
    liveSwitchStates: null,
    coupledSet: {},
    soundEnabled: false,
    progress: { solved: {}, dailySolved: {} }
  };

  // Dragging state
  var drag = {
    active: false,
    pointerId: null,
    path: [],
    didDragMove: false,
    erasing: false,
    snapshotBefore: null
  };

  // DOM refs
  var el = {
    svg: document.getElementById("rail-svg"),
    levelTierTag: document.getElementById("level-tier-tag"),
    levelTitle: document.getElementById("level-title"),
    levelSubtitle: document.getElementById("level-subtitle"),
    dailyActiveBadge: document.getElementById("daily-active-badge"),
    dailyHeaderBtn: document.getElementById("btn-daily-header"),
    dailyHeaderLabel: document.getElementById("daily-header-label"),
    dailyDateLabel: document.getElementById("daily-date-label"),
    budgetPill: document.getElementById("budget-pill"),
    tracksUsed: document.getElementById("tracks-used"),
    tracksBudget: document.getElementById("tracks-budget"),
    remainingLabel: document.getElementById("remaining-label"),
    solvedCount: document.getElementById("solved-count"),
    statusBanner: document.getElementById("status-banner"),
    statusText: document.getElementById("status-text"),
    btnRun: document.getElementById("btn-run"),
    btnRunLabel: document.getElementById("btn-run-label"),
    btnStep: document.getElementById("btn-step"),
    btnUndo: document.getElementById("btn-undo"),
    btnRedo: document.getElementById("btn-redo"),
    btnClear: document.getElementById("btn-clear"),
    btnHint: document.getElementById("btn-hint"),
    btnSound: document.getElementById("btn-sound"),
    btnHelp: document.getElementById("btn-help"),
    levelList: document.getElementById("level-list"),
    winModal: document.getElementById("win-modal"),
    winTierBadge: document.getElementById("win-tier-badge"),
    winTitle: document.getElementById("win-modal-title"),
    winCopy: document.getElementById("win-modal-copy"),
    winTracksVal: document.getElementById("win-tracks-val"),
    winOrderVal: document.getElementById("win-order-val"),
    winTicksVal: document.getElementById("win-ticks-val"),
    btnCopyScore: document.getElementById("btn-copy-score"),
    copyScoreLabel: document.getElementById("copy-score-label"),
    btnNextLevel: document.getElementById("btn-next-level"),
    btnCloseWin: document.getElementById("btn-close-win"),
    helpModal: document.getElementById("help-modal"),
    btnCloseHelp: document.getElementById("btn-close-help"),
    btnStartPlaying: document.getElementById("btn-start-playing")
  };

  /* =========================================================================
     SOFT WEB AUDIO SFX (muted by default)
     ========================================================================= */
  var audioCtx = null;
  function playTone(freq, dur, type, gainVal) {
    if (!state.soundEnabled) return;
    try {
      if (!audioCtx) {
        var Ctx = window.AudioContext || window.webkitAudioContext;
        if (!Ctx) return;
        audioCtx = new Ctx();
      }
      if (audioCtx.state === "suspended") audioCtx.resume();
      var osc = audioCtx.createOscillator();
      var g = audioCtx.createGain();
      osc.type = type || "triangle";
      osc.frequency.setValueAtTime(freq, audioCtx.currentTime);
      g.gain.setValueAtTime(gainVal || 0.06, audioCtx.currentTime);
      g.gain.exponentialRampToValueAtTime(0.001, audioCtx.currentTime + (dur || 0.09));
      osc.connect(g);
      g.connect(audioCtx.destination);
      osc.start();
      osc.stop(audioCtx.currentTime + (dur || 0.09));
    } catch (_) {}
  }

  function sfxPlace() { playTone(320, 0.065, "triangle", 0.055); }
  function sfxErase() { playTone(210, 0.055, "sine", 0.045); }
  function sfxSwitch() { playTone(520, 0.075, "triangle", 0.06); }
  function sfxCouple() { playTone(660, 0.11, "sine", 0.07); }
  function sfxError() { playTone(160, 0.18, "sawtooth", 0.045); }
  function sfxWin() {
    playTone(523.25, 0.14, "triangle", 0.06);
    setTimeout(function () { playTone(659.25, 0.14, "triangle", 0.06); }, 100);
    setTimeout(function () { playTone(783.99, 0.24, "triangle", 0.07); }, 200);
  }

  /* =========================================================================
     DAILY ROUTE (America/Chicago) & LOCALSTORAGE
     ========================================================================= */
  function computeDailyRoute() {
    var dateStr;
    try {
      dateStr = new Intl.DateTimeFormat("en-CA", {
        timeZone: "America/Chicago",
        year: "numeric",
        month: "2-digit",
        day: "2-digit"
      }).format(new Date());
    } catch (_) {
      dateStr = new Date().toISOString().slice(0, 10);
    }
    var hash = 0;
    for (var i = 0; i < dateStr.length; i++) {
      hash = ((hash * 31) + dateStr.charCodeAt(i)) >>> 0;
    }
    state.dailyDateStr = dateStr;
    state.dailyLevelIndex = hash % LEVELS.length;
    el.dailyDateLabel.textContent = dateStr + " CT";
  }

  function loadProgress() {
    try {
      var raw = localStorage.getItem(STORAGE_KEY);
      if (raw) {
        var parsed = JSON.parse(raw);
        if (parsed && typeof parsed === "object") {
          state.progress.solved = parsed.solved || {};
          state.progress.dailySolved = parsed.dailySolved || {};
          state.soundEnabled = Boolean(parsed.soundEnabled);
        }
      }
    } catch (_) {}
    updateSoundBtn();
  }

  function saveProgress() {
    try {
      localStorage.setItem(STORAGE_KEY, JSON.stringify({
        solved: state.progress.solved,
        dailySolved: state.progress.dailySolved,
        soundEnabled: state.soundEnabled
      }));
    } catch (_) {}
  }

  function updateSoundBtn() {
    el.btnSound.setAttribute("aria-pressed", state.soundEnabled ? "true" : "false");
    el.btnSound.title = state.soundEnabled ? "Sound effects (on)" : "Sound effects (muted)";
  }

  /* =========================================================================
     LEVEL HELPERS
     ========================================================================= */
  function currentLevel() {
    return LEVELS[state.levelIndex];
  }

  function isCellFixed(lv, r, c) {
    if (lv.depot.r === r && lv.depot.c === c) return "depot";
    for (var i = 0; i < lv.cars.length; i++) {
      if (lv.cars[i].r === r && lv.cars[i].c === c) return "car";
    }
    for (var j = 0; j < (lv.obstacles || []).length; j++) {
      if (lv.obstacles[j].r === r && lv.obstacles[j].c === c) return "obstacle";
    }
    for (var k = 0; k < (lv.fixedTracks || []).length; k++) {
      if (lv.fixedTracks[k].r === r && lv.fixedTracks[k].c === c) {
        return lv.fixedTracks[k].type === "switch" ? "switch" : "fixed";
      }
    }
    return null;
  }

  function getFixedTrack(lv, r, c) {
    for (var k = 0; k < (lv.fixedTracks || []).length; k++) {
      if (lv.fixedTracks[k].r === r && lv.fixedTracks[k].c === c) return lv.fixedTracks[k];
    }
    return null;
  }

  function playerTrackArray() {
    return Object.keys(state.playerTracks).map(function (k) {
      return state.playerTracks[k];
    });
  }

  function cloneEditState() {
    return {
      playerTracks: JSON.parse(JSON.stringify(state.playerTracks)),
      switchOverrides: JSON.parse(JSON.stringify(state.switchOverrides))
    };
  }

  function pushUndo(snapshot) {
    state.undoStack.push(snapshot || cloneEditState());
    if (state.undoStack.length > 60) state.undoStack.shift();
    state.redoStack = [];
    updateUndoRedoButtons();
  }

  function updateUndoRedoButtons() {
    el.btnUndo.disabled = state.running || state.undoStack.length === 0;
    el.btnRedo.disabled = state.running || state.redoStack.length === 0;
  }

  function setStatus(text, tone) {
    el.statusText.textContent = text;
    el.statusBanner.setAttribute("data-tone", tone || "neutral");
  }

  function defaultStatusForLevel(lv) {
    var hasAutoFlip = (lv.fixedTracks || []).some(function (f) { return f.type === "switch" && f.autoFlip; });
    var hasToggle = (lv.fixedTracks || []).some(function (f) { return f.type === "switch" && f.toggleable; });
    if (hasAutoFlip) {
      return "Click a Brass Switch to toggle its starting branch. Auto-Flip switches (ringed) alternate after each car passes.";
    }
    if (hasToggle) {
      return "Click any toggleable Brass Switch to flip its active gold branch before pressing Run Train.";
    }
    return "Drag across cells to lay curves and straights, click a track to rotate, or right-click to erase.";
  }

  /* =========================================================================
     LOAD LEVEL & UI SYNC
     ========================================================================= */
  function loadLevel(index, asDaily) {
    stopSimulation(true);
    state.levelIndex = index;
    state.isDailyMode = Boolean(asDaily);
    var lv = currentLevel();
    state.activeTier = lv.tier;
    state.playerTracks = {};
    state.switchOverrides = {};
    state.undoStack = [];
    state.redoStack = [];
    state.hint = null;
    state.failure = null;
    state.coupledSet = {};
    state.liveSwitchStates = null;

    // Header & meta
    el.levelTierTag.textContent = lv.tierName;
    el.levelTierTag.setAttribute("data-tier", lv.tier);
    var numStr = lv.id < 10 ? "0" + lv.id : String(lv.id);
    el.levelTitle.textContent = numStr + " · " + lv.name;
    el.levelSubtitle.textContent = lv.subtitle;
    el.dailyActiveBadge.hidden = !state.isDailyMode;
    el.dailyHeaderBtn.classList.toggle("is-active", state.isDailyMode);

    setStatus(defaultStatusForLevel(lv), "neutral");
    syncTierTabs();
    renderLevelList();
    updateBudgetUI();
    updateUndoRedoButtons();
    renderBoard();
  }

  function updateBudgetUI() {
    var lv = currentLevel();
    var used = Object.keys(state.playerTracks).length;
    var left = Math.max(0, lv.budget - used);
    el.tracksUsed.textContent = String(used);
    el.tracksBudget.textContent = String(lv.budget);
    el.remainingLabel.textContent = left + " left";
    el.budgetPill.classList.toggle("is-full", used >= lv.budget);

    var solvedTotal = Object.keys(state.progress.solved).length;
    el.solvedCount.textContent = String(solvedTotal);
  }

  function syncTierTabs() {
    var tabs = document.querySelectorAll(".rs-tier-tab");
    tabs.forEach(function (t) {
      var active = t.getAttribute("data-tier") === state.activeTier;
      t.classList.toggle("is-active", active);
      t.setAttribute("aria-selected", active ? "true" : "false");
    });
  }

  function renderLevelList() {
    el.levelList.innerHTML = "";
    LEVELS.forEach(function (lv, idx) {
      if (lv.tier !== state.activeTier) return;
      var btn = document.createElement("button");
      btn.type = "button";
      btn.className = "rs-level-item" + (idx === state.levelIndex ? " is-current" : "");
      btn.setAttribute("role", "listitem");

      var solvedInfo = state.progress.solved[lv.id];
      var numStr = lv.id < 10 ? "0" + lv.id : String(lv.id);
      var rightHtml = solvedInfo
        ? '<span class="rs-level-item__badge"><span>' + solvedInfo.best + '/' + lv.budget + '</span><span class="rs-level-item__check" aria-label="Solved"><svg viewBox="0 0 16 16"><path d="M3.5 8.5l3 3 6-6.5"/></svg></span></span>'
        : '<span class="rs-level-item__badge">' + lv.budget + ' pcs</span>';

      btn.innerHTML =
        '<span class="rs-level-item__left">' +
          '<span class="rs-level-item__num">' + numStr + '</span>' +
          '<span class="rs-level-item__name">' + lv.name + '</span>' +
        '</span>' +
        rightHtml;

      btn.addEventListener("click", function () {
        loadLevel(idx, false);
      });
      el.levelList.appendChild(btn);
    });
  }

  /* =========================================================================
     NEIGHBOR CONNECTION INFERENCE (effortless track laying)
     ========================================================================= */
  function neighborConnectsToward(lv, r, c, dirFromCell) {
    var d = DIR_DELTA[dirFromCell];
    var nr = r + d.dr;
    var nc = c + d.dc;
    if (nr < 0 || nr >= lv.rows || nc < 0 || nc >= lv.cols) return false;
    var needed = OPPOSITE[dirFromCell];

    if (lv.depot.r === nr && lv.depot.c === nc) {
      return lv.depot.entryDir === needed;
    }
    for (var i = 0; i < lv.cars.length; i++) {
      if (lv.cars[i].r === nr && lv.cars[i].c === nc) {
        return lv.cars[i].dir === needed;
      }
    }
    var ft = getFixedTrack(lv, nr, nc);
    if (ft) {
      if (ft.type === "cross") return true;
      if (ft.type === "track") return ft.conns.indexOf(needed) !== -1;
      if (ft.type === "switch") {
        return ft.stem === needed || ft.branchA === needed || ft.branchB === needed;
      }
    }
    var pt = state.playerTracks[cellKey(nr, nc)];
    if (pt) {
      return pt.conns.indexOf(needed) !== -1;
    }
    return false;
  }

  function inferSmartTrack(lv, r, c) {
    var openDirs = [];
    DIR_ORDER.forEach(function (dir) {
      if (neighborConnectsToward(lv, r, c, dir)) openDirs.push(dir);
    });
    if (openDirs.length >= 2) return normPair(openDirs[0], openDirs[1]);
    if (openDirs.length === 1) return normPair(openDirs[0], OPPOSITE[openDirs[0]]);
    return ["W", "E"];
  }

  function nextRotatedShape(lv, r, c, currentConns) {
    var openDirs = [];
    DIR_ORDER.forEach(function (dir) {
      if (neighborConnectsToward(lv, r, c, dir)) openDirs.push(dir);
    });
    var idx = 0;
    for (var i = 0; i < ALL_SHAPES.length; i++) {
      if (samePair(ALL_SHAPES[i], currentConns)) {
        idx = i;
        break;
      }
    }
    return ALL_SHAPES[(idx + 1) % ALL_SHAPES.length].slice();
  }

  function placeOrUpdateCell(r, c, conns, recordUndo) {
    var lv = currentLevel();
    if (isCellFixed(lv, r, c)) return false;
    var k = cellKey(r, c);
    var exists = Boolean(state.playerTracks[k]);
    if (!exists && Object.keys(state.playerTracks).length >= lv.budget) {
      setStatus("Track budget reached (" + lv.budget + "/" + lv.budget + "). Erase a piece or click Clear to adjust.", "hint");
      return false;
    }
    if (recordUndo) pushUndo();
    state.playerTracks[k] = { r: r, c: c, type: "track", conns: normPair(conns[0], conns[1]) };
    state.hint = null;
    state.failure = null;
    sfxPlace();
    updateBudgetUI();
    renderBoard();
    return true;
  }

  function eraseCell(r, c, recordUndo) {
    var k = cellKey(r, c);
    if (!state.playerTracks[k]) return false;
    if (recordUndo) pushUndo();
    delete state.playerTracks[k];
    state.hint = null;
    state.failure = null;
    sfxErase();
    updateBudgetUI();
    renderBoard();
    return true;
  }

  function toggleSwitchAt(r, c) {
    var lv = currentLevel();
    var ft = getFixedTrack(lv, r, c);
    if (!ft || ft.type !== "switch" || !ft.toggleable) return false;
    pushUndo();
    var k = cellKey(r, c);
    var cur = Object.prototype.hasOwnProperty.call(state.switchOverrides, k)
      ? state.switchOverrides[k]
      : ft.active;
    state.switchOverrides[k] = 1 - cur;
    state.hint = null;
    state.failure = null;
    sfxSwitch();
    renderBoard();
    return true;
  }

  /* =========================================================================
     SVG RENDERING — ARCHITECTURAL DIORAMA
     ========================================================================= */
  function svgEl(tag, attrs) {
    var n = document.createElementNS(SVG_NS, tag);
    if (attrs) {
      Object.keys(attrs).forEach(function (k) {
        n.setAttribute(k, String(attrs[k]));
      });
    }
    return n;
  }

  function cellOrigin(r, c) {
    return { x: PAD + c * CELL, y: PAD + r * CELL };
  }

  function edgeMid(r, c, dir) {
    var o = cellOrigin(r, c);
    if (dir === "N") return { x: o.x + CELL / 2, y: o.y };
    if (dir === "S") return { x: o.x + CELL / 2, y: o.y + CELL };
    if (dir === "W") return { x: o.x, y: o.y + CELL / 2 };
    return { x: o.x + CELL, y: o.y + CELL / 2 };
  }

  function cellCenter(r, c) {
    var o = cellOrigin(r, c);
    return { x: o.x + CELL / 2, y: o.y + CELL / 2 };
  }

  function quadPoint(p0, p1, p2, t) {
    var mt = 1 - t;
    return {
      x: mt * mt * p0.x + 2 * mt * t * p1.x + t * t * p2.x,
      y: mt * mt * p0.y + 2 * mt * t * p1.y + t * t * p2.y
    };
  }

  function quadTangent(p0, p1, p2, t) {
    var dx = 2 * (1 - t) * (p1.x - p0.x) + 2 * t * (p2.x - p1.x);
    var dy = 2 * (1 - t) * (p1.y - p0.y) + 2 * t * (p2.y - p1.y);
    return Math.atan2(dy, dx) * (180 / Math.PI);
  }

  function drawRailPath(parent, r, c, d1, d2, styleOpts) {
    var opts = styleOpts || {};
    var p0 = edgeMid(r, c, d1);
    var p1 = cellCenter(r, c);
    var p2 = edgeMid(r, c, d2);
    var dStr = "M " + p0.x + " " + p0.y + " Q " + p1.x + " " + p1.y + " " + p2.x + " " + p2.y;

    var g = svgEl("g", { opacity: opts.opacity != null ? opts.opacity : 1 });

    // Gravel ballast bed
    if (!opts.noBallast) {
      g.appendChild(svgEl("path", {
        d: dStr,
        fill: "none",
        stroke: opts.isPlayer ? "rgba(214, 198, 168, 0.92)" : "rgba(196, 188, 174, 0.92)",
        "stroke-width": 34,
        "stroke-linecap": "butt"
      }));
    }

    // Wooden crossties sampled along Bezier
    if (!opts.noTies) {
      var steps = 5;
      for (var s = 1; s <= steps; s++) {
        var t = (s - 0.5) / steps;
        var pt = quadPoint(p0, p1, p2, t);
        var ang = quadTangent(p0, p1, p2, t);
        var tie = svgEl("rect", {
          x: -3.2,
          y: -14,
          width: 6.4,
          height: 28,
          rx: 1.5,
          fill: opts.isPlayer ? "#7B5B3A" : "#5D5248",
          transform: "translate(" + pt.x.toFixed(1) + "," + pt.y.toFixed(1) + ") rotate(" + ang.toFixed(1) + ")"
        });
        g.appendChild(tie);
      }
    }

    // Dual steel rails (offset via crisp wide stroke + inner cutout)
    var railColor = opts.highlightGold
      ? "#C9A227"
      : (opts.muted ? "#8D969E" : (opts.isPlayer ? "#2A4A5E" : "#253440"));

    // Outer rail pair
    g.appendChild(svgEl("path", {
      d: dStr,
      fill: "none",
      stroke: railColor,
      "stroke-width": opts.highlightGold ? 18 : 16,
      "stroke-linecap": "butt"
    }));
    // Inner gauge cutout
    g.appendChild(svgEl("path", {
      d: dStr,
      fill: "none",
      stroke: opts.isPlayer ? "#D6C6A8" : "#C4BCAE",
      "stroke-width": 9.5,
      "stroke-linecap": "butt"
    }));
    // Inner ties re-accent so sleepers show cleanly between rails
    if (!opts.noTies) {
      for (var s2 = 1; s2 <= 5; s2++) {
        var t2 = (s2 - 0.5) / 5;
        var pt2 = quadPoint(p0, p1, p2, t2);
        var ang2 = quadTangent(p0, p1, p2, t2);
        g.appendChild(svgEl("rect", {
          x: -2.4,
          y: -5,
          width: 4.8,
          height: 10,
          rx: 1,
          fill: opts.isPlayer ? "#7B5B3A" : "#5D5248",
          transform: "translate(" + pt2.x.toFixed(1) + "," + pt2.y.toFixed(1) + ") rotate(" + ang2.toFixed(1) + ")"
        }));
      }
    }

    // Active gold centerline accent for active switch branch
    if (opts.highlightGold) {
      g.appendChild(svgEl("path", {
        d: dStr,
        fill: "none",
        stroke: "#F4D66D",
        "stroke-width": 2.8,
        "stroke-dasharray": "6 5",
        "stroke-linecap": "round"
      }));
    }

    parent.appendChild(g);
  }

  function drawObstacle(parent, o) {
    var ctr = cellCenter(o.r, o.c);
    var g = svgEl("g", { transform: "translate(" + ctr.x + "," + ctr.y + ")" });

    if (o.kind === "boulder") {
      // Limestone quarry outcrop
      g.appendChild(svgEl("ellipse", { cx: 3, cy: 14, rx: 32, ry: 18, fill: "rgba(7,40,60,0.16)" }));
      g.appendChild(svgEl("polygon", {
        points: "-28,8 -20,-18 6,-24 28,-8 24,18 -10,22",
        fill: "#CFC7B8",
        stroke: "#8E8677",
        "stroke-width": 2,
        "stroke-linejoin": "round"
      }));
      g.appendChild(svgEl("polygon", {
        points: "-20,-18 6,-24 14,-4 -8,0",
        fill: "#E5DFD3"
      }));
      g.appendChild(svgEl("polygon", {
        points: "6,-24 28,-8 24,18 14,-4",
        fill: "#B6AEA0"
      }));
    } else if (o.kind === "pines") {
      // Architectural conifer pine cluster
      var trees = [
        { x: -16, y: 8, s: 18, c: "#2E4E37" },
        { x: 15, y: 10, s: 17, c: "#34583E" },
        { x: 0, y: -10, s: 22, c: "#3D6747" }
      ];
      trees.forEach(function (tr) {
        g.appendChild(svgEl("circle", { cx: tr.x + 3, cy: tr.y + 4, r: tr.s, fill: "rgba(7,40,60,0.18)" }));
        g.appendChild(svgEl("circle", { cx: tr.x, cy: tr.y, r: tr.s, fill: tr.c, stroke: "#1F3726", "stroke-width": 1.6 }));
        g.appendChild(svgEl("circle", { cx: tr.x - 3, cy: tr.y - 3, r: tr.s * 0.55, fill: "#52825B" }));
        g.appendChild(svgEl("circle", { cx: tr.x, cy: tr.y, r: 2.6, fill: "#9BC29E" }));
      });
    } else if (o.kind === "pond") {
      // Fox River teal inlet pond
      g.appendChild(svgEl("path", {
        d: "M -30,-4 C -30,-24 -4,-28 16,-22 C 34,-16 34,12 18,22 C 0,30 -30,20 -30,-4 Z",
        fill: "#1A6B7A",
        stroke: "#D8CFBE",
        "stroke-width": 3.5
      }));
      g.appendChild(svgEl("path", {
        d: "M -14,-8 Q 0,-13 12,-6",
        fill: "none",
        stroke: "rgba(255,252,247,0.45)",
        "stroke-width": 2,
        "stroke-linecap": "round"
      }));
      g.appendChild(svgEl("path", {
        d: "M -10,8 Q 4,3 16,10",
        fill: "none",
        stroke: "rgba(255,252,247,0.35)",
        "stroke-width": 1.8,
        "stroke-linecap": "round"
      }));
    }
    parent.appendChild(g);
  }

  function drawSwitchCell(parent, sw, activeVal) {
    var activeBranch = activeVal === 0 ? sw.branchA : sw.branchB;
    var inactiveBranch = activeVal === 0 ? sw.branchB : sw.branchA;

    // Draw inactive branch first (muted), then active branch highlighted in gold
    drawRailPath(parent, sw.r, sw.c, sw.stem, inactiveBranch, { muted: true, opacity: 0.72 });
    drawRailPath(parent, sw.r, sw.c, sw.stem, activeBranch, { highlightGold: true, noBallast: true });

    var ctr = cellCenter(sw.r, sw.c);
    var g = svgEl("g", { transform: "translate(" + ctr.x + "," + ctr.y + ")" });

    // Toggleable brass lever hub vs fixed merge hub
    if (sw.toggleable) {
      g.appendChild(svgEl("circle", {
        cx: 0, cy: 0, r: 17,
        fill: "#0B3D5C",
        stroke: "#C9A227",
        "stroke-width": 2.8
      }));
      // Auto-flip ring emblem
      if (sw.autoFlip) {
        g.appendChild(svgEl("path", {
          d: "M -11,-5 A 12,12 0 0 1 11,-5",
          fill: "none",
          stroke: "#F4D66D",
          "stroke-width": 2,
          "stroke-linecap": "round"
        }));
        g.appendChild(svgEl("path", {
          d: "M 11,5 A 12,12 0 0 1 -11,5",
          fill: "none",
          stroke: "#F4D66D",
          "stroke-width": 2,
          "stroke-linecap": "round"
        }));
      }
      // Directional brass pointer toward active branch
      var pAng = activeBranch === "E" ? 0 : activeBranch === "S" ? 90 : activeBranch === "W" ? 180 : -90;
      g.appendChild(svgEl("path", {
        d: "M -5,0 L 6,0 M 2,-4 L 7,0 L 2,4",
        fill: "none",
        stroke: "#FFFCF7",
        "stroke-width": 2.3,
        "stroke-linecap": "round",
        "stroke-linejoin": "round",
        transform: "rotate(" + pAng + ")"
      }));
    } else {
      // Fixed merge junction rivet
      g.appendChild(svgEl("circle", {
        cx: 0, cy: 0, r: 9.5,
        fill: "#334756",
        stroke: "#D8CFBE",
        "stroke-width": 2
      }));
      g.appendChild(svgEl("circle", { cx: 0, cy: 0, r: 3.2, fill: "#C9A227" }));
    }

    parent.appendChild(g);
  }

  function drawDepot(parent, lv) {
    var dep = lv.depot;
    var ctr = cellCenter(dep.r, dep.c);
    var entry = edgeMid(dep.r, dep.c, dep.entryDir);

    // Entry track stub
    var stub = svgEl("line", {
      x1: entry.x, y1: entry.y, x2: ctr.x, y2: ctr.y,
      stroke: "#253440", "stroke-width": 16
    });
    parent.appendChild(stub);
    parent.appendChild(svgEl("line", {
      x1: entry.x, y1: entry.y, x2: ctr.x, y2: ctr.y,
      stroke: "#C9A227", "stroke-width": 5, "stroke-dasharray": "5 5"
    }));

    var g = svgEl("g", { transform: "translate(" + ctr.x + "," + ctr.y + ")" });

    // Limestone depot platform
    g.appendChild(svgEl("rect", {
      x: -36, y: -34, width: 72, height: 68, rx: 10,
      fill: "#EFE9DC", stroke: "#0B3D5C", "stroke-width": 2.6
    }));
    // Slate-navy locomotive body docked inside depot
    g.appendChild(svgEl("rect", {
      x: -24, y: -15, width: 48, height: 30, rx: 7,
      fill: "#0B3D5C", stroke: "#C9A227", "stroke-width": 2
    }));
    // Brass steam dome & headlamp
    g.appendChild(svgEl("circle", { cx: 6, cy: 0, r: 7, fill: "#C9A227", stroke: "#07283C", "stroke-width": 1.5 }));
    g.appendChild(svgEl("rect", { x: -18, y: -10, width: 15, height: 20, rx: 3, fill: "#1A6B7A" }));

    // Coupling order dots along top of depot roof
    var total = lv.cars.length;
    var startX = -((total - 1) * 18) / 2;
    for (var i = 1; i <= total; i++) {
      var coupled = Boolean(state.coupledSet[i]);
      var cx = startX + (i - 1) * 18;
      g.appendChild(svgEl("circle", {
        cx: cx, cy: -24, r: 7.5,
        fill: coupled ? "#C9A227" : "#FFFCF7",
        stroke: "#0B3D5C", "stroke-width": 1.6
      }));
      var txt = svgEl("text", {
        x: cx, y: -20.5,
        "text-anchor": "middle",
        "font-family": "Outfit, sans-serif",
        "font-size": 10,
        "font-weight": 700,
        fill: coupled ? "#07283C" : "#0B3D5C"
      });
      txt.textContent = String(i);
      g.appendChild(txt);
    }

    // "DEPOT" micro-label at bottom
    var lbl = svgEl("text", {
      x: 0, y: 28,
      "text-anchor": "middle",
      "font-family": "Outfit, sans-serif",
      "font-size": 9.5,
      "font-weight": 700,
      "letter-spacing": "0.08em",
      fill: "#0B3D5C"
    });
    lbl.textContent = "DEPOT";
    g.appendChild(lbl);

    parent.appendChild(g);
  }

  function drawCarStartPad(parent, c) {
    var ctr = cellCenter(c.r, c.c);
    var exit = edgeMid(c.r, c.c, c.dir);

    // Ballast & siding stub
    parent.appendChild(svgEl("line", {
      x1: ctr.x, y1: ctr.y, x2: exit.x, y2: exit.y,
      stroke: "rgba(196,188,174,0.9)", "stroke-width": 30
    }));
    parent.appendChild(svgEl("line", {
      x1: ctr.x, y1: ctr.y, x2: exit.x, y2: exit.y,
      stroke: "#253440", "stroke-width": 15
    }));
    parent.appendChild(svgEl("line", {
      x1: ctr.x, y1: ctr.y, x2: exit.x, y2: exit.y,
      stroke: "#C4BCAE", "stroke-width": 8.5
    }));

    // Subtle buffer stop behind car
    var ang = c.dir === "E" ? 0 : c.dir === "S" ? 90 : c.dir === "W" ? 180 : -90;
    var g = svgEl("g", { transform: "translate(" + ctr.x + "," + ctr.y + ") rotate(" + ang + ")" });
    g.appendChild(svgEl("rect", {
      x: -34, y: -14, width: 6, height: 28, rx: 2,
      fill: "#7A5C0E", stroke: "#07283C", "stroke-width": 1.2
    }));
    // Launch direction chevron near exit edge
    g.appendChild(svgEl("path", {
      d: "M 34,-6 L 42,0 L 34,6",
      fill: "none", stroke: "#C9A227", "stroke-width": 2.6,
      "stroke-linecap": "round", "stroke-linejoin": "round"
    }));
    parent.appendChild(g);
  }

  function createTrainCarNode(carId, x, y, angleDeg) {
    var palette = {
      1: { body: "#0B3D5C", roof: "#14537A", trim: "#C9A227", numBg: "#FFFCF7", numFg: "#07283C" },
      2: { body: "#9E4B2B", roof: "#B85C38", trim: "#F3E7C7", numBg: "#FFFCF7", numFg: "#7A341A" },
      3: { body: "#1A6B7A", roof: "#248294", trim: "#E0C45A", numBg: "#FFFCF7", numFg: "#0E4853" }
    }[carId] || { body: "#0B3D5C", roof: "#14537A", trim: "#C9A227", numBg: "#FFFCF7", numFg: "#07283C" };

    var g = svgEl("g", {
      class: "rs-car-node",
      "data-car-id": carId,
      transform: "translate(" + x.toFixed(1) + "," + y.toFixed(1) + ") rotate(" + angleDeg.toFixed(1) + ")"
    });

    // Drop shadow
    g.appendChild(svgEl("rect", {
      x: -25, y: -13, width: 52, height: 30, rx: 8,
      fill: "rgba(7,40,60,0.28)"
    }));
    // Coupler nib front & back
    g.appendChild(svgEl("rect", { x: 24, y: -4, width: 7, height: 8, rx: 2, fill: "#4E5359" }));
    g.appendChild(svgEl("rect", { x: -30, y: -4, width: 6, height: 8, rx: 2, fill: "#4E5359" }));
    // Coach chassis
    g.appendChild(svgEl("rect", {
      x: -26, y: -16, width: 52, height: 32, rx: 8,
      fill: palette.body, stroke: palette.trim, "stroke-width": 2.2
    }));
    // Inner clerestory roof
    g.appendChild(svgEl("rect", {
      x: -20, y: -11, width: 40, height: 22, rx: 5,
      fill: palette.roof
    }));
    // Counter-rotated number medallion so digits always stay upright!
    var med = svgEl("g", { transform: "rotate(" + (-angleDeg).toFixed(1) + ")" });
    med.appendChild(svgEl("circle", {
      cx: 0, cy: 0, r: 10.5,
      fill: palette.numBg, stroke: palette.trim, "stroke-width": 1.8
    }));
    var num = svgEl("text", {
      x: 0, y: 4.5,
      "text-anchor": "middle",
      "font-family": "Outfit, sans-serif",
      "font-size": 13.5,
      "font-weight": 700,
      fill: palette.numFg
    });
    num.textContent = String(carId);
    med.appendChild(num);
    g.appendChild(med);

    return g;
  }

  var carLayerRef = null;

  function renderBoard(customCarPos) {
    var lv = currentLevel();
    var w = lv.cols * CELL + PAD * 2;
    var h = lv.rows * CELL + PAD * 2;
    el.svg.setAttribute("viewBox", "0 0 " + w + " " + h);
    el.svg.innerHTML = "";

    // Board architectural backing plate
    el.svg.appendChild(svgEl("rect", {
      x: 4, y: 4, width: w - 8, height: h - 8, rx: 14,
      fill: "rgba(255, 252, 247, 0.44)",
      stroke: "rgba(11, 61, 92, 0.32)",
      "stroke-width": 2
    }));

    // Layer 1: Grid tiles
    var gridLayer = svgEl("g", { class: "rs-layer-grid" });
    for (var r = 0; r < lv.rows; r++) {
      for (var c = 0; c < lv.cols; c++) {
        var o = cellOrigin(r, c);
        var fixedKind = isCellFixed(lv, r, c);
        gridLayer.appendChild(svgEl("rect", {
          x: o.x + 2, y: o.y + 2, width: CELL - 4, height: CELL - 4, rx: 7,
          fill: fixedKind ? "rgba(247, 243, 235, 0.42)" : "rgba(255, 252, 247, 0.34)",
          stroke: "rgba(11, 61, 92, 0.16)",
          "stroke-width": 1.2
        }));
      }
    }
    el.svg.appendChild(gridLayer);

    // Layer 2: Fixed obstacles & car start pads
    var envLayer = svgEl("g", { class: "rs-layer-env" });
    (lv.obstacles || []).forEach(function (o) { drawObstacle(envLayer, o); });
    lv.cars.forEach(function (c) { drawCarStartPad(envLayer, c); });
    el.svg.appendChild(envLayer);

    // Layer 3: Fixed tracks, switches, crossings, and player tracks
    var trackLayer = svgEl("g", { class: "rs-layer-tracks" });
    (lv.fixedTracks || []).forEach(function (ft) {
      if (ft.type === "track") {
        drawRailPath(trackLayer, ft.r, ft.c, ft.conns[0], ft.conns[1], { isPlayer: false });
      } else if (ft.type === "cross") {
        drawRailPath(trackLayer, ft.r, ft.c, "W", "E", { isPlayer: false });
        drawRailPath(trackLayer, ft.r, ft.c, "N", "S", { isPlayer: false, noBallast: true });
        var cc = cellCenter(ft.r, ft.c);
        trackLayer.appendChild(svgEl("rect", {
          x: cc.x - 11, y: cc.y - 11, width: 22, height: 22, rx: 3,
          fill: "none", stroke: "#C9A227", "stroke-width": 2.2
        }));
      } else if (ft.type === "switch") {
        var sk = cellKey(ft.r, ft.c);
        var act = state.liveSwitchStates && Object.prototype.hasOwnProperty.call(state.liveSwitchStates, sk)
          ? state.liveSwitchStates[sk]
          : (Object.prototype.hasOwnProperty.call(state.switchOverrides, sk) ? state.switchOverrides[sk] : ft.active);
        drawSwitchCell(trackLayer, ft, act);
      }
    });

    Object.keys(state.playerTracks).forEach(function (k) {
      var pt = state.playerTracks[k];
      drawRailPath(trackLayer, pt.r, pt.c, pt.conns[0], pt.conns[1], { isPlayer: true });
    });
    el.svg.appendChild(trackLayer);

    // Layer 4: Hint ghost overlay
    if (state.hint) {
      var hintLayer = svgEl("g", { class: "rs-layer-hint" });
      if (state.hint.type === "track") {
        var hp0 = edgeMid(state.hint.r, state.hint.c, state.hint.conns[0]);
        var hp1 = cellCenter(state.hint.r, state.hint.c);
        var hp2 = edgeMid(state.hint.r, state.hint.c, state.hint.conns[1]);
        hintLayer.appendChild(svgEl("path", {
          d: "M " + hp0.x + " " + hp0.y + " Q " + hp1.x + " " + hp1.y + " " + hp2.x + " " + hp2.y,
          fill: "none", stroke: "#C9A227", "stroke-width": 12,
          "stroke-dasharray": "9 6", "stroke-linecap": "round",
          class: "rs-hint-pulse"
        }));
      } else if (state.hint.type === "switch") {
        var hc = cellCenter(state.hint.r, state.hint.c);
        hintLayer.appendChild(svgEl("circle", {
          cx: hc.x, cy: hc.y, r: 28,
          fill: "none", stroke: "#C9A227", "stroke-width": 4,
          "stroke-dasharray": "7 5",
          class: "rs-hint-pulse"
        }));
      }
      el.svg.appendChild(hintLayer);
    }

    // Layer 5: Depot
    var depotLayer = svgEl("g", { class: "rs-layer-depot" });
    drawDepot(depotLayer, lv);
    el.svg.appendChild(depotLayer);

    // Layer 6: Cars
    carLayerRef = svgEl("g", { class: "rs-layer-cars" });
    renderCarsIntoLayer(customCarPos);
    el.svg.appendChild(carLayerRef);

    // Layer 7: Failure highlight ring
    if (state.failure) {
      var fc = cellCenter(state.failure.r, state.failure.c);
      el.svg.appendChild(svgEl("circle", {
        cx: fc.x, cy: fc.y, r: 34,
        fill: "rgba(178, 58, 43, 0.14)",
        stroke: "#B23A2B", "stroke-width": 4,
        class: "rs-error-pulse"
      }));
    }

    // Layer 8: Interactive hit cells
    var hitLayer = svgEl("g", { class: "rs-layer-hit" });
    for (var rr = 0; rr < lv.rows; rr++) {
      for (var cc2 = 0; cc2 < lv.cols; cc2++) {
        var orig = cellOrigin(rr, cc2);
        var fk = isCellFixed(lv, rr, cc2);
        var ftObj = fk === "switch" ? getFixedTrack(lv, rr, cc2) : null;
        var canToggle = ftObj && ftObj.toggleable;
        var hitClass = "rs-cell-hit" + (canToggle ? " rs-cell-hit--switch" : (fk ? " rs-cell-hit--locked" : ""));

        var gHit = svgEl("g", {
          class: hitClass,
          "data-r": rr,
          "data-c": cc2
        });
        gHit.appendChild(svgEl("rect", {
          x: orig.x, y: orig.y, width: CELL, height: CELL,
          fill: "transparent"
        }));
        if (!fk || canToggle) {
          gHit.appendChild(svgEl("rect", {
            class: "rs-cell-hover",
            x: orig.x + 3, y: orig.y + 3, width: CELL - 6, height: CELL - 6, rx: 7,
            fill: canToggle ? "rgba(201, 162, 39, 0.16)" : "rgba(11, 61, 92, 0.09)",
            stroke: canToggle ? "#C9A227" : "#0B3D5C",
            "stroke-width": 2
          }));
        }
        hitLayer.appendChild(gHit);
      }
    }
    el.svg.appendChild(hitLayer);
  }

  function renderCarsIntoLayer(customCarPos) {
    if (!carLayerRef) return;
    carLayerRef.innerHTML = "";
    var lv = currentLevel();
    if (customCarPos) {
      customCarPos.forEach(function (cp) {
        if (cp.hidden) return;
        carLayerRef.appendChild(createTrainCarNode(cp.id, cp.x, cp.y, cp.angle));
      });
      return;
    }
    lv.cars.forEach(function (c) {
      var ctr = cellCenter(c.r, c.c);
      var ang = c.dir === "E" ? 0 : c.dir === "S" ? 90 : c.dir === "W" ? 180 : -90;
      carLayerRef.appendChild(createTrainCarNode(c.id, ctr.x, ctr.y, ang));
    });
  }

  /* =========================================================================
     POINTER / DRAG-TO-CONNECT INTERACTION
     ========================================================================= */
  function getCellFromClientPoint(clientX, clientY) {
    var lv = currentLevel();
    var sx, sy;
    var ctm = el.svg.getScreenCTM && el.svg.getScreenCTM();
    if (ctm) {
      var pt = el.svg.createSVGPoint();
      pt.x = clientX;
      pt.y = clientY;
      var loc = pt.matrixTransform(ctm.inverse());
      sx = loc.x;
      sy = loc.y;
    } else {
      var rect = el.svg.getBoundingClientRect();
      var vb = el.svg.viewBox.baseVal;
      sx = ((clientX - rect.left) / rect.width) * vb.width;
      sy = ((clientY - rect.top) / rect.height) * vb.height;
    }
    var c = Math.floor((sx - PAD) / CELL);
    var r = Math.floor((sy - PAD) / CELL);
    if (r < 0 || r >= lv.rows || c < 0 || c >= lv.cols) return null;
    return { r: r, c: c };
  }

  function handlePointerDown(e) {
    if (state.running) {
      stopSimulation(true);
      return;
    }
    if (e.button === 2) {
      e.preventDefault();
      var rcRight = getCellFromClientPoint(e.clientX, e.clientY);
      if (rcRight) eraseCell(rcRight.r, rcRight.c, true);
      return;
    }
    if (e.button !== 0) return;

    var cell = getCellFromClientPoint(e.clientX, e.clientY);
    if (!cell) return;

    el.svg.setPointerCapture(e.pointerId);
    drag.active = true;
    drag.pointerId = e.pointerId;
    drag.path = [cell];
    drag.didDragMove = false;
    drag.erasing = state.tool === "erase";
    drag.snapshotBefore = cloneEditState();

    if (drag.erasing) {
      eraseCell(cell.r, cell.c, false);
    }
  }

  function handlePointerMove(e) {
    if (!drag.active || e.pointerId !== drag.pointerId) return;
    var cell = getCellFromClientPoint(e.clientX, e.clientY);
    if (!cell) return;
    var last = drag.path[drag.path.length - 1];
    if (last.r === cell.r && last.c === cell.c) return;

    var dir = dirBetween(last.r, last.c, cell.r, cell.c);
    if (!dir) return; // only step orthogonally

    drag.didDragMove = true;
    drag.path.push(cell);

    if (drag.erasing) {
      eraseCell(cell.r, cell.c, false);
      return;
    }

    var lv = currentLevel();
    // Update previous cell if it was editable and we have a 3-cell chain (prevPrev -> last -> cell)
    if (drag.path.length >= 3) {
      var prevPrev = drag.path[drag.path.length - 3];
      var dIn = dirBetween(last.r, last.c, prevPrev.r, prevPrev.c);
      var dOut = dir;
      if (dIn && dOut && dIn !== dOut && !isCellFixed(lv, last.r, last.c)) {
        placeOrUpdateCell(last.r, last.c, [dIn, dOut], false);
      }
    } else if (!isCellFixed(lv, last.r, last.c)) {
      // First drag segment out of an editable cell: connect opposite or existing open neighbor + dir
      var existingLast = state.playerTracks[cellKey(last.r, last.c)];
      if (existingLast && existingLast.conns.indexOf(dir) === -1) {
        placeOrUpdateCell(last.r, last.c, [existingLast.conns[0], dir], false);
      } else if (!existingLast) {
        placeOrUpdateCell(last.r, last.c, [OPPOSITE[dir], dir], false);
      }
    }

    // Place connecting straight in new cell if editable
    if (!isCellFixed(lv, cell.r, cell.c)) {
      var backDir = OPPOSITE[dir];
      var openOther = null;
      DIR_ORDER.forEach(function (od) {
        if (od !== backDir && neighborConnectsToward(lv, cell.r, cell.c, od)) {
          openOther = od;
        }
      });
      placeOrUpdateCell(cell.r, cell.c, [backDir, openOther || dir], false);
    }
  }

  function handlePointerUp(e) {
    if (!drag.active || e.pointerId !== drag.pointerId) return;
    drag.active = false;
    try { el.svg.releasePointerCapture(e.pointerId); } catch (_) {}

    var cell = drag.path[0];
    var lv = currentLevel();

    if (drag.didDragMove) {
      // Commit undo snapshot if anything actually changed
      if (JSON.stringify(drag.snapshotBefore) !== JSON.stringify(cloneEditState())) {
        pushUndo(drag.snapshotBefore);
      }
      return;
    }

    // Single click behavior
    if (drag.erasing) {
      if (JSON.stringify(drag.snapshotBefore) !== JSON.stringify(cloneEditState())) {
        pushUndo(drag.snapshotBefore);
      }
      return;
    }

    var fk = isCellFixed(lv, cell.r, cell.c);
    if (fk === "switch") {
      toggleSwitchAt(cell.r, cell.c);
      return;
    }
    if (fk) return;

    var k = cellKey(cell.r, cell.c);
    var existing = state.playerTracks[k];

    if (state.selectedPiece) {
      if (existing && samePair(existing.conns, state.selectedPiece)) {
        placeOrUpdateCell(cell.r, cell.c, nextRotatedShape(lv, cell.r, cell.c, existing.conns), true);
      } else {
        placeOrUpdateCell(cell.r, cell.c, state.selectedPiece, true);
      }
      return;
    }

    if (existing) {
      placeOrUpdateCell(cell.r, cell.c, nextRotatedShape(lv, cell.r, cell.c, existing.conns), true);
    } else {
      placeOrUpdateCell(cell.r, cell.c, inferSmartTrack(lv, cell.r, cell.c), true);
    }
  }

  /* =========================================================================
     60FPS ANIMATION & STEP PREVIEW
     ========================================================================= */
  function evalMovePosition(mv, u) {
    // u in [0, 1] across a single tick:
    // 0..0.5: exit second half of fromCell (center -> edgeMid(fromOutDir))
    // 0.5..1.0: enter first half of toCell (edgeMid(toInDir) -> center)
    if (u <= 0.5) {
      var s = u * 2; // 0..1
      var pStart = cellCenter(mv.fromR, mv.fromC);
      var pExit = edgeMid(mv.fromR, mv.fromC, mv.fromOutDir);
      if (mv.fromInDir && mv.fromInDir !== OPPOSITE[mv.fromOutDir]) {
        // Follow second half of curve in fromCell: t in [0.5, 1]
        var pIn = edgeMid(mv.fromR, mv.fromC, mv.fromInDir);
        var t = 0.5 + 0.5 * s;
        var pt = quadPoint(pIn, pStart, pExit, t);
        return { x: pt.x, y: pt.y, angle: quadTangent(pIn, pStart, pExit, t) };
      }
      var x = pStart.x + (pExit.x - pStart.x) * s;
      var y = pStart.y + (pExit.y - pStart.y) * s;
      return { x: x, y: y, angle: Math.atan2(pExit.y - pStart.y, pExit.x - pStart.x) * (180 / Math.PI) };
    } else {
      var s2 = (u - 0.5) * 2; // 0..1
      var pEntry = edgeMid(mv.toR, mv.toC, mv.toInDir);
      var pCenter = cellCenter(mv.toR, mv.toC);
      if (!mv.arrived && mv.nextOutDir && mv.toInDir !== OPPOSITE[mv.nextOutDir]) {
        var pOut = edgeMid(mv.toR, mv.toC, mv.nextOutDir);
        var t2 = 0.5 * s2;
        var pt2 = quadPoint(pEntry, pCenter, pOut, t2);
        return { x: pt2.x, y: pt2.y, angle: quadTangent(pEntry, pCenter, pOut, t2) };
      }
      var x2 = pEntry.x + (pCenter.x - pEntry.x) * s2;
      var y2 = pEntry.y + (pCenter.y - pEntry.y) * s2;
      return { x: x2, y: y2, angle: Math.atan2(pCenter.y - pEntry.y, pCenter.x - pEntry.x) * (180 / Math.PI) };
    }
  }

  function startSimulation(stepOnly) {
    var lv = currentLevel();
    state.hint = null;
    state.failure = null;

    if (!state.simResult || !stepOnly) {
      state.simResult = simulateLevel(lv, playerTrackArray(), state.switchOverrides);
      state.stepIndex = 0;
      state.coupledSet = {};
      state.liveSwitchStates = null;
    }

    if (stepOnly) {
      state.stepping = true;
      state.running = false;
      var frames = state.simResult.frames;
      if (state.stepIndex < frames.length) {
        var fr = frames[state.stepIndex];
        state.liveSwitchStates = fr.switchesAfter;
        fr.coupledIds.forEach(function (id) { state.coupledSet[id] = true; });
        if (fr.coupledThisTick && fr.coupledThisTick.length) sfxCouple();
        var positions = fr.moves.map(function (mv) {
          var pos = evalMovePosition(mv, 1);
          return { id: mv.id, x: pos.x, y: pos.y, angle: pos.angle, hidden: mv.arrived };
        });
        renderBoard(positions);
        state.stepIndex += 1;
        setStatus("Step preview: beat " + fr.tick + " of " + frames.length + ".", "neutral");
        if (state.stepIndex === frames.length) {
          finishSimulationOutcome();
        }
      } else {
        finishSimulationOutcome();
      }
      return;
    }

    // Full animated run
    state.running = true;
    state.stepping = false;
    el.btnRun.classList.add("is-running");
    el.btnRunLabel.textContent = "Stop";
    updateUndoRedoButtons();
    setStatus("Running consist toward Fox Valley Depot...", "neutral");

    var totalFrames = state.simResult.frames.length;
    if (totalFrames === 0) {
      finishSimulationOutcome();
      return;
    }

    state.animStartMs = null;
    var lastFrameIdx = -1;

    function tickAnim(now) {
      if (!state.running) return;
      if (state.animStartMs === null) state.animStartMs = now;
      var elapsed = Math.max(0, now - state.animStartMs);
      var rawTick = elapsed / TICK_MS;
      var frameIdx = Math.max(0, Math.floor(rawTick));
      var u = rawTick - frameIdx;

      if (frameIdx >= totalFrames) {
        // Finalize last frame
        var finalFr = state.simResult.frames[totalFrames - 1];
        state.liveSwitchStates = finalFr.switchesAfter;
        finalFr.coupledIds.forEach(function (id) { state.coupledSet[id] = true; });
        renderBoard(finalFr.moves.map(function (mv) {
          var pEnd = evalMovePosition(mv, 1);
          return { id: mv.id, x: pEnd.x, y: pEnd.y, angle: pEnd.angle, hidden: mv.arrived };
        }));
        finishSimulationOutcome();
        return;
      }

      var fr = state.simResult.frames[frameIdx];
      if (frameIdx !== lastFrameIdx) {
        lastFrameIdx = frameIdx;
        state.liveSwitchStates = fr.switchesBefore;
        if (frameIdx > 0) {
          var prevFr = state.simResult.frames[frameIdx - 1];
          prevFr.coupledIds.forEach(function (id) { state.coupledSet[id] = true; });
          if (prevFr.coupledThisTick && prevFr.coupledThisTick.length) sfxCouple();
        }
        renderBoard();
      }

      var carPositions = fr.moves.map(function (mv) {
        var pos = evalMovePosition(mv, Math.min(1, Math.max(0, u)));
        return { id: mv.id, x: pos.x, y: pos.y, angle: pos.angle, hidden: false };
      });
      renderCarsIntoLayer(carPositions);

      state.animRaf = requestAnimationFrame(tickAnim);
    }

    state.animRaf = requestAnimationFrame(tickAnim);
  }

  function finishSimulationOutcome() {
    var res = state.simResult;
    var lv = currentLevel();
    state.running = false;
    el.btnRun.classList.remove("is-running");
    el.btnRunLabel.textContent = "Run Train";
    updateUndoRedoButtons();

    if (res.status === "WIN") {
      sfxWin();
      var used = Object.keys(state.playerTracks).length;
      var prev = state.progress.solved[lv.id];
      state.progress.solved[lv.id] = {
        best: prev ? Math.min(prev.best, used) : used
      };
      if (state.isDailyMode || state.levelIndex === state.dailyLevelIndex) {
        state.progress.dailySolved[state.dailyDateStr] = used;
      }
      saveProgress();
      updateBudgetUI();
      renderLevelList();
      setStatus("Route cleared! All cars coupled cleanly in " + used + "/" + lv.budget + " tracks.", "success");
      showWinModal(used, res.ticks);
    } else {
      sfxError();
      state.failure = res.failure || null;
      state.liveSwitchStates = null;
      state.coupledSet = {};
      setStatus(res.reason || "Route incomplete — adjust your tracks and try again.", "error");
      renderBoard();
    }
  }

  function stopSimulation(resetBoard) {
    if (state.animRaf) {
      cancelAnimationFrame(state.animRaf);
      state.animRaf = null;
    }
    state.running = false;
    state.stepping = false;
    state.simResult = null;
    state.stepIndex = 0;
    state.liveSwitchStates = null;
    state.coupledSet = {};
    el.btnRun.classList.remove("is-running");
    el.btnRunLabel.textContent = "Run Train";
    updateUndoRedoButtons();
    if (resetBoard) {
      state.failure = null;
      renderBoard();
    }
  }

  /* =========================================================================
     NON-SPOILING HINT
     ========================================================================= */
  function showOneHint() {
    if (state.running) stopSimulation(true);
    var lv = currentLevel();
    var sol = lv.solution;

    // 1. Check toggleable switches first
    var swKeys = Object.keys(sol.switchStates || {});
    for (var i = 0; i < swKeys.length; i++) {
      var sk = swKeys[i];
      var parts = sk.split(",").map(Number);
      var ft = getFixedTrack(lv, parts[0], parts[1]);
      var curVal = Object.prototype.hasOwnProperty.call(state.switchOverrides, sk)
        ? state.switchOverrides[sk]
        : (ft ? ft.active : 0);
      if (curVal !== sol.switchStates[sk]) {
        state.hint = { type: "switch", r: parts[0], c: parts[1] };
        setStatus("Hint: Click the highlighted Brass Switch to toggle its starting branch.", "hint");
        renderBoard();
        return;
      }
    }

    // 2. Find first missing or misoriented track piece
    for (var j = 0; j < sol.tracks.length; j++) {
      var t = sol.tracks[j];
      var pt = state.playerTracks[cellKey(t.r, t.c)];
      if (!pt || !samePair(pt.conns, t.conns)) {
        state.hint = { type: "track", r: t.r, c: t.c, conns: t.conns.slice() };
        setStatus("Hint: Place the outlined brass track segment shown on the board.", "hint");
        renderBoard();
        return;
      }
    }

    setStatus("Your tracks and switches already match a valid route — press Run Train.", "success");
  }

  /* =========================================================================
     WIN MODAL & COPY SCORE CARD (ZERO EMOJIS)
     ========================================================================= */
  function showWinModal(used, ticks) {
    var lv = currentLevel();
    el.winTierBadge.textContent = state.isDailyMode ? "Daily Route Cleared" : (lv.tierName + " · Route " + lv.id);
    el.winTitle.textContent = lv.name + " Cleared";
    el.winCopy.textContent = "All cars coupled cleanly at the Fox Valley Depot.";
    el.winTracksVal.textContent = used + " / " + lv.budget;
    el.winOrderVal.textContent = lv.cars.length === 3 ? "1 → 2 → 3" : "1 → 2";
    el.winTicksVal.textContent = String(ticks);
    el.copyScoreLabel.textContent = "Copy Score Card";
    el.btnNextLevel.style.display = state.levelIndex < LEVELS.length - 1 ? "" : "none";
    el.winModal.hidden = false;
  }

  function buildScoreCardText() {
    var lv = currentLevel();
    var used = Object.keys(state.playerTracks).length;
    var consist = lv.cars.length === 3 ? "1 -> 2 -> 3" : "1 -> 2";
    var line2 = state.isDailyMode
      ? "Daily Route (" + state.dailyDateStr + ") — " + lv.name
      : lv.tierName + " #" + lv.id + " — " + lv.name;
    return [
      "Rail Switch · Fox Valley Daily Digest",
      line2,
      "Solved in " + used + "/" + lv.budget + " tracks · Consist: " + consist,
      "https://foxvalleydailydigest.com/games/rail-switch/"
    ].join("\n");
  }

  /* =========================================================================
     EVENT WIRING
     ========================================================================= */
  el.svg.addEventListener("pointerdown", handlePointerDown);
  el.svg.addEventListener("pointermove", handlePointerMove);
  el.svg.addEventListener("pointerup", handlePointerUp);
  el.svg.addEventListener("pointercancel", handlePointerUp);
  el.svg.addEventListener("contextmenu", function (e) { e.preventDefault(); });

  el.btnRun.addEventListener("click", function () {
    if (state.running) stopSimulation(true);
    else startSimulation(false);
  });

  el.btnStep.addEventListener("click", function () {
    if (state.running) stopSimulation(true);
    startSimulation(true);
  });

  el.btnUndo.addEventListener("click", function () {
    if (state.running || !state.undoStack.length) return;
    state.redoStack.push(cloneEditState());
    var prev = state.undoStack.pop();
    state.playerTracks = prev.playerTracks;
    state.switchOverrides = prev.switchOverrides;
    state.hint = null;
    state.failure = null;
    updateUndoRedoButtons();
    updateBudgetUI();
    renderBoard();
  });

  el.btnRedo.addEventListener("click", function () {
    if (state.running || !state.redoStack.length) return;
    state.undoStack.push(cloneEditState());
    var next = state.redoStack.pop();
    state.playerTracks = next.playerTracks;
    state.switchOverrides = next.switchOverrides;
    state.hint = null;
    state.failure = null;
    updateUndoRedoButtons();
    updateBudgetUI();
    renderBoard();
  });

  el.btnClear.addEventListener("click", function () {
    if (state.running) stopSimulation(true);
    if (!Object.keys(state.playerTracks).length && !Object.keys(state.switchOverrides).length) return;
    pushUndo();
    state.playerTracks = {};
    state.switchOverrides = {};
    state.hint = null;
    state.failure = null;
    updateBudgetUI();
    setStatus(defaultStatusForLevel(currentLevel()), "neutral");
    renderBoard();
  });

  el.btnHint.addEventListener("click", showOneHint);

  el.btnSound.addEventListener("click", function () {
    state.soundEnabled = !state.soundEnabled;
    updateSoundBtn();
    saveProgress();
    if (state.soundEnabled) sfxSwitch();
  });

  el.btnHelp.addEventListener("click", function () { el.helpModal.hidden = false; });
  el.btnCloseHelp.addEventListener("click", function () { el.helpModal.hidden = true; });
  el.btnStartPlaying.addEventListener("click", function () { el.helpModal.hidden = true; });
  el.helpModal.addEventListener("click", function (e) {
    if (e.target === el.helpModal) el.helpModal.hidden = true;
  });

  el.btnCloseWin.addEventListener("click", function () {
    el.winModal.hidden = true;
    stopSimulation(true);
  });
  el.winModal.addEventListener("click", function (e) {
    if (e.target === el.winModal) {
      el.winModal.hidden = true;
      stopSimulation(true);
    }
  });
  el.btnNextLevel.addEventListener("click", function () {
    el.winModal.hidden = true;
    if (state.levelIndex < LEVELS.length - 1) {
      loadLevel(state.levelIndex + 1, false);
    }
  });
  el.btnCopyScore.addEventListener("click", function () {
    var text = buildScoreCardText();
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(function () {
        el.copyScoreLabel.textContent = "Copied";
      }).catch(function () {
        el.copyScoreLabel.textContent = "Ready to Copy";
      });
    } else {
      el.copyScoreLabel.textContent = "Copied";
    }
  });

  el.dailyHeaderBtn.addEventListener("click", function () {
    loadLevel(state.dailyLevelIndex, true);
  });

  // Tool & direct piece buttons
  document.querySelectorAll(".rs-tool-btn").forEach(function (btn) {
    btn.addEventListener("click", function () {
      state.tool = btn.getAttribute("data-tool");
      if (state.tool === "erase") state.selectedPiece = null;
      syncToolUI();
    });
  });

  document.querySelectorAll(".rs-piece-btn").forEach(function (btn) {
    btn.addEventListener("click", function () {
      var code = btn.getAttribute("data-piece");
      var pair = [code[0], code[1]];
      if (state.selectedPiece && samePair(state.selectedPiece, pair)) {
        state.selectedPiece = null;
      } else {
        state.tool = "auto";
        state.selectedPiece = pair;
      }
      syncToolUI();
    });
  });

  function syncToolUI() {
    document.querySelectorAll(".rs-tool-btn").forEach(function (b) {
      var active = b.getAttribute("data-tool") === state.tool;
      b.classList.toggle("is-active", active);
      b.setAttribute("aria-checked", active ? "true" : "false");
    });
    document.querySelectorAll(".rs-piece-btn").forEach(function (b) {
      var code = b.getAttribute("data-piece");
      var active = Boolean(state.selectedPiece && samePair(state.selectedPiece, [code[0], code[1]]));
      b.classList.toggle("is-active", active);
    });
  }

  // Tier tabs
  document.querySelectorAll(".rs-tier-tab").forEach(function (tab) {
    tab.addEventListener("click", function () {
      state.activeTier = tab.getAttribute("data-tier");
      syncTierTabs();
      renderLevelList();
    });
  });

  // Keyboard shortcuts
  document.addEventListener("keydown", function (e) {
    if (!el.winModal.hidden || !el.helpModal.hidden) {
      if (e.key === "Escape") {
        el.winModal.hidden = true;
        el.helpModal.hidden = true;
      }
      return;
    }
    if (e.target && (e.target.tagName === "INPUT" || e.target.tagName === "TEXTAREA")) return;
    if (e.key === " " || e.key === "Enter") {
      if (document.activeElement && document.activeElement.tagName === "BUTTON") return;
      e.preventDefault();
      if (state.running) stopSimulation(true);
      else startSimulation(false);
    } else if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "z") {
      e.preventDefault();
      if (e.shiftKey) el.btnRedo.click();
      else el.btnUndo.click();
    } else if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "y") {
      e.preventDefault();
      el.btnRedo.click();
    } else if (e.key.toLowerCase() === "h") {
      showOneHint();
    }
  });

  // Expose tiny debug/test hooks for automated Playwright verification
  root.__RAIL_SWITCH__ = {
    loadLevel: loadLevel,
    applySolution: function () {
      var lv = currentLevel();
      state.playerTracks = {};
      lv.solution.tracks.forEach(function (t) {
        state.playerTracks[cellKey(t.r, t.c)] = { r: t.r, c: t.c, type: "track", conns: t.conns.slice() };
      });
      state.switchOverrides = Object.assign({}, lv.solution.switchStates || {});
      updateBudgetUI();
      renderBoard();
    },
    runNow: function () { startSimulation(false); }
  };

  // Boot
  loadProgress();
  computeDailyRoute();
  loadLevel(0, false);
})(typeof window !== "undefined" ? window : globalThis);
