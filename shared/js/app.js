// Vanilla JavaScript enhancements for SIS Module 4:
// - Light/Dark theme toggle saved in localStorage
// - Mobile side rail drawer
// - Toast notifications
// - Reusable confirmation modal for delete / archive actions
// - Password show/hide toggle
// - Filter auto-submit with live status feedback
// - Syllabus editor: dynamic learning objectives, grading 100% validator, drag-and-drop & up/down unit reorder
// - Resource upload: File vs External Link toggle & dynamic unit selector per course

(function () {
  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => [...root.querySelectorAll(sel)];

  // ---------- Toast Notifications ----------
  let toastTimer = null;
  window.toast = function (msg) {
    const el = $(".toast");
    if (!el || !msg) return;
    el.textContent = msg;
    el.classList.add("show");
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => el.classList.remove("show"), 3000);
  };

  // Trigger a toast if a flash message was just rendered
  const flashWrap = $("[data-flash-toast]");
  if (flashWrap && flashWrap.dataset.flashToast) {
    setTimeout(() => window.toast(flashWrap.dataset.flashToast), 120);
  }

  // ---------- Light / Dark Theme Toggle ----------
  const root = document.documentElement;
  const moonSvg = '<svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20.5 13.2A8.5 8.5 0 1 1 10.8 3.5a6.6 6.6 0 0 0 9.7 9.7z"/></svg>';
  const sunSvg  = '<svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2.5v2M12 19.5v2M4.6 4.6 6 6M18 18l1.4 1.4M2.5 12h2M19.5 12h2M4.6 19.4 6 18M18 6l1.4-1.4"/></svg>';

  function syncThemeUI() {
    const isDark = root.dataset.theme === "dark";
    $$("[data-theme-toggle]").forEach((btn) => {
      const svg = btn.querySelector("svg");
      if (svg) svg.outerHTML = isDark ? sunSvg : moonSvg;
      btn.setAttribute("aria-label", isDark ? "Switch to light mode" : "Switch to dark mode");
    });
    $$("[data-theme-label]").forEach((lbl) => {
      lbl.textContent = isDark ? "Light mode" : "Dark mode";
    });
  }

  document.addEventListener("click", (e) => {
    if (!e.target.closest("[data-theme-toggle]")) return;
    root.dataset.theme = root.dataset.theme === "dark" ? "light" : "dark";
    localStorage.setItem("sis-mod4-theme", root.dataset.theme);
    syncThemeUI();
    window.toast(root.dataset.theme === "dark" ? "Dark mode enabled" : "Light mode enabled");
  });
  syncThemeUI();

  // ---------- Mobile Side Rail ----------
  const appEl = $("#app");
  const scrim = $("[data-rail-close]");
  function setRailOpen(open) {
    if (!appEl) return;
    appEl.classList.toggle("rail-open", open);
    if (scrim) scrim.hidden = !open;
  }
  document.addEventListener("click", (e) => {
    if (e.target.closest("[data-rail-open]")) setRailOpen(true);
    else if (e.target.closest("[data-rail-close]")) setRailOpen(false);
  });

  // ---------- Reusable Confirmation Modal ----------
  const confirmModal = $("#confirm-modal");
  const confirmTitle = $("#confirm-modal-title");
  const confirmMsg   = $("#confirm-modal-msg");
  const confirmOk    = $("#confirm-modal-ok");
  let pendingForm = null;

  function closeModals() {
    $$(".modal.open").forEach((m) => m.classList.remove("open"));
    pendingForm = null;
  }

  document.addEventListener("submit", (e) => {
    if (e.defaultPrevented) return;
    const form = e.target;
    if (!form || !form.dataset || !form.dataset.confirmModal) return;
    if (form.dataset.confirmed === "1") return;
    e.preventDefault();
    pendingForm = form;
    if (confirmTitle) confirmTitle.textContent = form.dataset.confirmTitle || "Please Confirm";
    if (confirmMsg) confirmMsg.textContent = form.dataset.confirmModal;
    if (confirmOk) confirmOk.textContent = form.dataset.confirmOk || "Confirm";
    if (confirmModal) {
      confirmModal.classList.add("open");
      confirmOk?.focus();
    }
  });

  if (confirmOk) {
    confirmOk.addEventListener("click", () => {
      if (!pendingForm) return;
      pendingForm.dataset.confirmed = "1";
      const confirmFieldName = pendingForm.dataset.confirmField;
      if (confirmFieldName) {
        let hiddenInp = pendingForm.querySelector('input[name="' + confirmFieldName + '"]');
        if (!hiddenInp) {
          hiddenInp = document.createElement("input");
          hiddenInp.type = "hidden";
          hiddenInp.name = confirmFieldName;
          pendingForm.appendChild(hiddenInp);
        }
        hiddenInp.value = "1";
      }
      const formToRun = pendingForm;
      closeModals();
      formToRun.submit();
    });
  }

  $$("[data-modal]").forEach((btn) => {
    btn.addEventListener("click", () => {
      const m = document.getElementById(btn.dataset.modal);
      if (m) {
        m.classList.add("open");
        m.querySelector("input, select, textarea")?.focus();
      }
    });
  });

  $$(".modal").forEach((m) => {
    m.addEventListener("click", (e) => {
      if (e.target === m || e.target.closest("[data-close]")) closeModals();
    });
  });

  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape") {
      closeModals();
      setRailOpen(false);
    }
  });

  // ---------- Show/Hide Password Toggle ----------
  const eyeIcon = '<svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.8-6.5 10-6.5S22 12 22 12s-3.8 6.5-10 6.5S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>';
  $$('input[type="password"]').forEach((inp) => {
    if (inp.closest(".pw-wrap")) return;
    const wrap = document.createElement("div");
    wrap.className = "pw-wrap";
    inp.parentNode.insertBefore(wrap, inp);
    wrap.appendChild(inp);
    const btn = document.createElement("button");
    btn.type = "button";
    btn.className = "pw-toggle";
    btn.setAttribute("aria-label", "Show password");
    btn.innerHTML = eyeIcon;
    wrap.appendChild(btn);
    btn.addEventListener("click", () => {
      const show = inp.type === "password";
      inp.type = show ? "text" : "password";
      btn.setAttribute("aria-label", show ? "Hide password" : "Show password");
    });
  });

  // ---------- Print Button ----------
  $$("[data-print]").forEach((btn) => {
    btn.addEventListener("click", () => window.print());
  });

  // ---------- Demo Login Quick-Fill ----------
  $$("[data-fill-email]").forEach((btn) => {
    btn.addEventListener("click", () => {
      const emailEl = $("#email");
      const passEl  = $("#password");
      if (emailEl) emailEl.value = btn.dataset.fillEmail || "";
      if (passEl)  passEl.value  = btn.dataset.fillPass || "";
      window.toast("Demo credentials filled — click Log in");
      emailEl?.focus();
    });
  });

  // ---------- Auto-Submit Filter Form with Live Feedback ----------
  const filterForm = $("[data-auto-filter]");
  if (filterForm) {
    const statusEl = $("[data-filter-status]");
    const submitWithFeedback = () => {
      if (statusEl) statusEl.textContent = "Updating results...";
      const pageInput = filterForm.querySelector('input[name="page"]');
      if (pageInput) pageInput.value = "1";
      filterForm.submit();
    };
    $$("select", filterForm).forEach((sel) => {
      sel.addEventListener("change", submitWithFeedback);
    });
    const searchInput = $('input[type="search"], input[name="q"]', filterForm);
    if (searchInput) {
      let debounce = null;
      searchInput.addEventListener("input", () => {
        if (statusEl) statusEl.textContent = "Typing filter...";
        clearTimeout(debounce);
        debounce = setTimeout(submitWithFeedback, 550);
      });
    }
  }

  // ---------- Resource Upload/Edit: File vs External Link Toggle ----------
  const typeRadios = $$('input[name="type"]');
  if (typeRadios.length) {
    const fileGroup = $("#upload-file-group");
    const linkGroup = $("#upload-link-group");
    const syncType = () => {
      const checked = $('input[name="type"]:checked')?.value || "file";
      if (fileGroup) fileGroup.hidden = (checked !== "file");
      if (linkGroup) linkGroup.hidden = (checked !== "link");
    };
    typeRadios.forEach((r) => r.addEventListener("change", syncType));
    syncType();
  }

  // ---------- Resource Upload/Edit: Filter Unit Options by Selected Course ----------
  const courseSel = $("#resource-course-select");
  const unitSel   = $("#resource-unit-select");
  if (courseSel && unitSel && window.MOD4_UNITS_BY_COURSE) {
    const renderUnits = () => {
      const cid = courseSel.value;
      const keep = unitSel.dataset.selected || unitSel.value || "";
      const list = window.MOD4_UNITS_BY_COURSE[cid] || [];
      unitSel.innerHTML = '<option value="">— General / Not linked to a specific unit —</option>';
      list.forEach((u) => {
        const opt = document.createElement("option");
        opt.value = String(u.id);
        opt.textContent = "Week " + u.week_number + ": " + u.title;
        if (String(u.id) === String(keep)) opt.selected = true;
        unitSel.appendChild(opt);
      });
      unitSel.dataset.selected = "";
    };
    courseSel.addEventListener("change", renderUnits);
    renderUnits();
  }

  // ---------- Syllabus Editor: Dynamic Learning Objectives ----------
  const objList = $("#objectives-list");
  const addObjBtn = $("#add-objective-btn");
  if (objList && addObjBtn) {
    const createObjRow = (val = "") => {
      const row = document.createElement("div");
      row.className = "dyn-row";
      row.innerHTML =
        '<input type="text" name="objectives[]" placeholder="e.g., Design normalized relational database schemas" required>' +
        '<button type="button" class="btn btn-ghost btn-sm" data-remove-row aria-label="Remove objective">Remove</button>';
      row.querySelector("input").value = val;
      return row;
    };
    addObjBtn.addEventListener("click", () => {
      const row = createObjRow("");
      objList.appendChild(row);
      row.querySelector("input").focus();
    });
    objList.addEventListener("click", (e) => {
      const btn = e.target.closest("[data-remove-row]");
      if (!btn) return;
      if ($$(".dyn-row", objList).length <= 1) {
        btn.closest(".dyn-row").querySelector("input").value = "";
        return;
      }
      btn.closest(".dyn-row").remove();
    });
  }

  // ---------- Syllabus Editor: Dynamic Grading Components (Must Total 100%) ----------
  const gradeList = $("#grading-list");
  const addGradeBtn = $("#add-grade-btn");
  const gradeTotalEl = $("#grading-total-val");
  const gradeMeterEl = $("#grading-total-meter");
  const gradeBarEl   = $("#grading-total-bar");
  const syllabusForm = $("#syllabus-main-form");

  if (gradeList && addGradeBtn) {
    const recalcGrading = () => {
      let sum = 0;
      $$('input[name="grade_percent[]"]', gradeList).forEach((inp) => {
        const v = parseFloat(inp.value);
        if (!isNaN(v)) sum += v;
      });
      sum = Math.round(sum * 100) / 100;
      if (gradeTotalEl) gradeTotalEl.textContent = sum + "%";
      if (gradeBarEl) gradeBarEl.style.width = Math.min(100, Math.max(0, sum)) + "%";
      if (gradeMeterEl) {
        const ok = Math.abs(sum - 100) < 0.01;
        gradeMeterEl.classList.toggle("valid", ok);
        gradeMeterEl.classList.toggle("invalid", !ok);
      }
      return sum;
    };

    addGradeBtn.addEventListener("click", () => {
      const row = document.createElement("div");
      row.className = "dyn-row";
      row.innerHTML =
        '<input type="text" name="grade_name[]" minlength="2" maxlength="80" placeholder="Component name (e.g., Quizzes)" required>' +
        '<input type="number" name="grade_percent[]" class="pct-input" inputmode="numeric" data-digits-only min="1" max="100" maxlength="3" step="1" placeholder="%" required>' +
        '<button type="button" class="btn btn-ghost btn-sm" data-remove-row>Remove</button>';
      gradeList.appendChild(row);
      row.querySelector("input").focus();
      recalcGrading();
    });

    gradeList.addEventListener("input", recalcGrading);
    gradeList.addEventListener("click", (e) => {
      const btn = e.target.closest("[data-remove-row]");
      if (!btn) return;
      if ($$(".dyn-row", gradeList).length <= 1) return;
      btn.closest(".dyn-row").remove();
      recalcGrading();
    });

    if (syllabusForm) {
      syllabusForm.addEventListener("submit", (e) => {
        const total = recalcGrading();
        if (Math.abs(total - 100) >= 0.01) {
          e.preventDefault();
          window.toast("Grading components must total exactly 100% (currently " + total + "%).");
          gradeMeterEl?.scrollIntoView({ behavior: "smooth", block: "center" });
        }
      });
    }
    recalcGrading();
  }

  // ---------- Syllabus Editor: Drag-and-Drop + Up/Down Unit Reordering ----------
  const unitList = $("#sortable-units");
  if (unitList && unitList.dataset.reorderUrl) {
    let draggedItem = null;

    const saveOrder = async () => {
      const ids = $$(".unit-item", unitList).map((li) => li.dataset.unitId);
      const csrf = unitList.dataset.csrf || "";
      const body = new URLSearchParams();
      body.set("_csrf", csrf);
      body.set("action", "reorder_units");
      body.set("order", ids.join(","));
      try {
        const res = await fetch(unitList.dataset.reorderUrl, {
          method: "POST",
          headers: { "Content-Type": "application/x-www-form-urlencoded", "X-Requested-With": "XMLHttpRequest" },
          body: body.toString(),
          credentials: "same-origin",
        });
        if (res.ok) {
          window.toast("Unit order saved");
        } else {
          let errMsg = "Could not save unit order";
          try {
            const payload = await res.json();
            if (payload && payload.error) errMsg = payload.error;
          } catch (_) {}
          window.toast(errMsg);
        }
      } catch (err) {
        window.toast("Network error while saving unit order");
      }
    };

    unitList.addEventListener("dragstart", (e) => {
      const item = e.target.closest(".unit-item");
      if (!item) return;
      draggedItem = item;
      item.classList.add("dragging");
      e.dataTransfer.effectAllowed = "move";
    });

    unitList.addEventListener("dragend", () => {
      if (draggedItem) draggedItem.classList.remove("dragging");
      $$(".unit-item.drag-over", unitList).forEach((el) => el.classList.remove("drag-over"));
      draggedItem = null;
    });

    unitList.addEventListener("dragover", (e) => {
      e.preventDefault();
      const target = e.target.closest(".unit-item");
      if (!target || !draggedItem || target === draggedItem) return;
      $$(".unit-item.drag-over", unitList).forEach((el) => el.classList.remove("drag-over"));
      target.classList.add("drag-over");
      const rect = target.getBoundingClientRect();
      const after = (e.clientY - rect.top) > rect.height / 2;
      if (after) target.after(draggedItem);
      else target.before(draggedItem);
    });

    unitList.addEventListener("drop", (e) => {
      e.preventDefault();
      $$(".unit-item.drag-over", unitList).forEach((el) => el.classList.remove("drag-over"));
      saveOrder();
    });

    unitList.addEventListener("click", (e) => {
      const upBtn = e.target.closest("[data-move-up]");
      const dnBtn = e.target.closest("[data-move-down]");
      if (!upBtn && !dnBtn) return;
      const item = e.target.closest(".unit-item");
      if (!item) return;
      if (upBtn && item.previousElementSibling) {
        item.previousElementSibling.before(item);
        saveOrder();
      } else if (dnBtn && item.nextElementSibling) {
        item.nextElementSibling.after(item);
        saveOrder();
      }
    });
  }

  // ---------- Block non-digit keystrokes on integer-only fields ----------
  document.addEventListener("keydown", (e) => {
    const inp = e.target.closest("[data-digits-only]");
    if (!inp) return;
    if (e.ctrlKey || e.metaKey || e.altKey) return;
    const allowed = ["Backspace", "Delete", "Tab", "ArrowLeft", "ArrowRight", "Home", "End", "Enter"];
    if (allowed.includes(e.key)) return;
    if (!/^\d$/.test(e.key)) {
      e.preventDefault();
    }
  });
  document.addEventListener("input", (e) => {
    const inp = e.target.closest("[data-digits-only]");
    if (!inp) return;
    let cleaned = inp.value.replace(/\D+/g, "");
    const maxLen = parseInt(inp.getAttribute("maxlength") || "0", 10);
    if (maxLen > 0) cleaned = cleaned.slice(0, maxLen);
    if (inp.value !== cleaned) inp.value = cleaned;
  });

  // ---------- Person / Program Name & Room / Lab Live Input Helpers ----------
  document.addEventListener("keydown", (e) => {
    const nameInp = e.target.closest("[data-person-name]");
    const roomInp = e.target.closest("[data-room-label]");
    if (!nameInp && !roomInp) return;
    if (e.ctrlKey || e.metaKey || e.altKey) return;
    const navKeys = ["Backspace", "Delete", "Tab", "ArrowLeft", "ArrowRight", "Home", "End", "Enter"];
    if (navKeys.includes(e.key)) return;
    if (nameInp && /[0-9<>@#$%^*_=+[\]{}\\|;:"/?!~`]/.test(e.key)) {
      e.preventDefault();
    }
    if (roomInp && !/^[A-Za-z0-9.\s]$/.test(e.key)) {
      e.preventDefault();
    }
  });
  document.addEventListener("input", (e) => {
    const nameInp = e.target.closest("[data-person-name]");
    if (nameInp) {
      const cleaned = nameInp.value.replace(/[0-9<>@#$%^*_=+[\]{}\\|;:"/?!~`]/g, "");
      if (nameInp.value !== cleaned) nameInp.value = cleaned;
    }
    const roomInp = e.target.closest("[data-room-label]");
    if (roomInp) {
      const cleaned = roomInp.value.replace(/[^A-Za-z0-9.\s]/g, "").slice(0, 25);
      if (roomInp.value !== cleaned) roomInp.value = cleaned;
    }
  });

  // ---------- Subject Code & Block / Section Live Input Helpers ----------
  document.addEventListener("keydown", (e) => {
    const subInp = e.target.closest("[data-subject-code]");
    const secInp = e.target.closest("[data-section-code]");
    if (!subInp && !secInp) return;
    if (e.ctrlKey || e.metaKey || e.altKey) return;
    const navKeys = ["Backspace", "Delete", "Tab", "ArrowLeft", "ArrowRight", "Home", "End", "Enter"];
    if (navKeys.includes(e.key)) return;
    if (subInp && !/^[A-Za-z0-9]$/.test(e.key)) {
      e.preventDefault();
    }
    if (secInp && !/^[1-4A-Za-z]$/.test(e.key)) {
      e.preventDefault();
    }
  });
  document.addEventListener("input", (e) => {
    const subInp = e.target.closest("[data-subject-code]");
    if (subInp) {
      const cleaned = subInp.value.toUpperCase().replace(/[^A-Z0-9]/g, "").slice(0, 7);
      if (subInp.value !== cleaned) subInp.value = cleaned;
    }
    const secInp = e.target.closest("[data-section-code]");
    if (secInp) {
      const cleaned = secInp.value.toUpperCase().replace(/[^1-4A-Z]/g, "").slice(0, 2);
      if (secInp.value !== cleaned) secInp.value = cleaned;
    }
  });

  // ---------- Class Offering: Filter Subjects, Blocks & Faculty by Program ----------
  const progSel = $("#course-program");
  const secSel  = $("#course-section");
  const facSel  = $("#instructor_id");
  const subjSel = $("#subject_id");
  const yrHint  = $("#course-year-hint");
  if (progSel && secSel && window.MOD4_SECTIONS_BY_PROGRAM) {
    const renderSubjects = () => {
      if (!subjSel || !window.MOD4_SUBJECTS_BY_PROGRAM) return;
      const pCode = progSel.value;
      const keep  = subjSel.dataset.selected || subjSel.value || "";
      const list  = window.MOD4_SUBJECTS_BY_PROGRAM[pCode] || [];
      subjSel.innerHTML = '<option value="">Select ' + (pCode ? pCode + ' ' : '') + 'subject...</option>';
      list.forEach((s) => {
        const opt = document.createElement("option");
        opt.value = String(s.id);
        opt.textContent = s.label;
        if (String(s.id) === String(keep)) opt.selected = true;
        subjSel.appendChild(opt);
      });
      subjSel.dataset.selected = "";
    };
    const renderSections = () => {
      const pCode   = progSel.value;
      const keep    = secSel.dataset.selected || secSel.value || "";
      const subjYr  = (subjSel && window.MOD4_SUBJECT_YEARS) ? (window.MOD4_SUBJECT_YEARS[subjSel.value] || 0) : 0;
      const allList = window.MOD4_SECTIONS_BY_PROGRAM[pCode] || [];
      const filtered = subjYr > 0 ? allList.filter((s) => s.year_level === subjYr) : allList;
      const list     = filtered.length ? filtered : allList;

      secSel.innerHTML = '<option value="">Select block...</option>';
      list.forEach((s) => {
        const opt = document.createElement("option");
        opt.value = s.code;
        opt.textContent = s.code + " (Year " + s.year_level + ")";
        if (s.code === keep) opt.selected = true;
        secSel.appendChild(opt);
      });
      if (!secSel.value && list.length > 0) {
        secSel.value = list[0].code;
      }
      secSel.dataset.selected = "";
      if (yrHint) {
        yrHint.textContent = subjYr > 0
          ? "Showing Year " + subjYr + " blocks for " + (pCode || "selected program") + " to match the selected subject."
          : "Block year (1–4) must match the subject's year level (e.g., CS201 -> 2A).";
      }
    };
    const renderFaculty = () => {
      if (!facSel || !window.MOD4_FACULTY_BY_PROGRAM) return;
      const pCode = progSel.value;
      const keep  = facSel.dataset.selected || facSel.value || "";
      const list  = window.MOD4_FACULTY_BY_PROGRAM[pCode] || [];
      facSel.innerHTML = '<option value="">Select ' + (pCode ? pCode + ' ' : '') + 'faculty instructor...</option>';
      list.forEach((f) => {
        const opt = document.createElement("option");
        opt.value = String(f.id);
        opt.textContent = f.label;
        if (String(f.id) === String(keep)) opt.selected = true;
        facSel.appendChild(opt);
      });
      if (!facSel.value && list.length === 1) {
        facSel.value = String(list[0].id);
      }
      facSel.dataset.selected = "";
    };
    progSel.addEventListener("change", () => {
      renderSubjects();
      renderSections();
      renderFaculty();
    });
    if (subjSel) subjSel.addEventListener("change", renderSections);
    renderSubjects();
    renderSections();
    renderFaculty();
  }

  // ---------- User Accounts Form: Show Program Dropdown Only for Student / Faculty / Chair ----------
  const userRoleSel  = $("#user-role");
  const userProgGrp  = $("#user-program-group");
  const userProgSel  = $("#user-program");
  if (userRoleSel && userProgGrp && userProgSel) {
    const syncUserProg = () => {
      const needsProg = ["student", "faculty", "chair"].includes(userRoleSel.value);
      userProgGrp.hidden   = !needsProg;
      userProgSel.required = needsProg;
      if (!needsProg) userProgSel.value = "";
    };
    userRoleSel.addEventListener("change", syncUserProg);
    syncUserProg();
  }

  // ---------- Subtle Pointer Parallax on Aurora Waves ----------
  const waves = $$(".waves svg");
  if (waves.length && !matchMedia("(prefers-reduced-motion: reduce)").matches && matchMedia("(pointer: fine)").matches) {
    addEventListener("pointermove", (e) => {
      const x = (e.clientX / innerWidth - 0.5).toFixed(3);
      const y = (e.clientY / innerHeight - 0.5).toFixed(3);
      waves.forEach((w) => {
        w.style.setProperty("--px", x);
        w.style.setProperty("--py", y);
      });
    }, { passive: true });
  }
})();
