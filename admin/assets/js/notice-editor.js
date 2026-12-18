(function () {
  "use strict";
  const form = document.getElementById("xn-editor");
  if (!form || !window.xgpRenderAnnouncement) return;
  const find = selector => form.querySelector(selector);
  const all = selector => Array.from(form.querySelectorAll(selector));
  const display = find("#src-news");
  const frame = find("#xn-frame");
  const empty = find("#xn-empty");
  const rows = all("[data-contact]");
  const tabs = all(".xn-tabs button");
  const devices = all(".xn-devices button");
  const mobile = find("#xn-mobile");
  const narrow = window.matchMedia("(max-width: 1050px)");
  // Keep field markers separate from the global clipboard action selector.
  const textFields = all("[data-xn-key]");
  const parts = all("[data-part]");
  const snapshot = () => JSON.stringify(Array.from(new FormData(form)));
  const original = find(".xn-error") ? null : snapshot();
  let htmlTimer, lastHtml, dirty = original === null;

  // Keep the selection across focus changes (especially the native colour dialog).
  let palette = null;
  function selection(field) {
    return {field, start: field.selectionStart, end: field.selectionEnd, value: field.value};
  }
  function edit(range, open, content, close, attribute) {
    const {field, start, end, value} = range;
    if (field.value !== value) return;
    const insert = open + content + close;
    const offset = start + (attribute ? open.indexOf(attribute) : open.length);
    field.focus();
    if (value.length - (end - start) + insert.length > field.maxLength) {
      const error = field.nextElementSibling;
      error.textContent = "插入格式后将超出 " + field.maxLength + " 字，请先精简内容。";
      error.hidden = false;
      return;
    }
    field.setRangeText(insert, start, end, "end");
    field.setSelectionRange(offset, offset + (attribute || content).length);
    field.dispatchEvent(new Event("input", {bubbles: true}));
  }
  function closePalette(restore = false) {
    if (!palette) return;
    const {panel, button, originalRange: {field, start, end, value}} = palette;
    palette = null;
    panel.hidden = true;
    button.setAttribute("aria-expanded", "false");
    update(null);
    if (restore && field.value === value) {
      field.focus();
      field.setSelectionRange(start, end);
    }
  }
  function colorRange(originalRange) {
    const range = {...originalRange};
    const {start, end, value} = range;
    const text = value.slice(start, end);
    // Recolour a complete run produced by this toolbar rather than nesting spans.
    const existing = value.slice(0, start).match(/<span style="color:(#[0-9a-f]{6})">$/i);
    const wrapped = text.match(/^<span style="color:(#[0-9a-f]{6})">([^<>]*)<\/span>$/i);
    if (wrapped) return {range, content: wrapped[2], initial: wrapped[1]};
    if (existing && value.startsWith("</span>", end) && !text.includes("</span>")) {
      range.start -= existing[0].length;
      range.end += "</span>".length;
      return {range, content: text, initial: existing[1]};
    }
    return {range, content: text};
  }
  function chooseColor(raw, commit = false, preview = true) {
    if (!palette) return;
    const {panel, range, content} = palette;
    const {field, value, start, end} = range;
    const hex = panel.querySelector(".xn-hex");
    const note = panel.querySelector(".xn-color-note");
    let color = raw.trim().replace(/^#/, "").toLowerCase();
    if (color.length === 3) color = color.replace(/./g, c => c + c);
    const valid = /^[0-9a-f]{6}$/.test(color);
    color = "#" + color;
    const open = '<span style="color:' + color + '">';
    const next = value.slice(0, start) + open + content + "</span>" + value.slice(end);
    const fits = next.length <= field.maxLength;
    hex.setAttribute("aria-invalid", String(!valid));
    panel.querySelector(".xn-apply").disabled = !valid || !fits;
    note.classList.toggle("is-error", !valid || !fits);
    note.textContent = !valid ? "请填写 3 位或 6 位十六进制颜色，如 #1677FF。" :
      !fits ? "加上颜色后会超出 " + field.maxLength + " 字，请先精简内容。" :
      content ? "点选常用色直接应用；自定义颜色后请点「应用」。" : "未选中文字，应用后可在光标处输入彩色文字。";
    if (valid) panel.querySelector('[type="color"]').value = color;
    panel.querySelectorAll("[data-swatch]").forEach(btn =>
      btn.setAttribute("aria-pressed", String(valid && btn.dataset.swatch === color)));
    if (commit && valid && fits) {
      closePalette();
      edit(range, open, content, "</span>");
      return;
    }
    palette.preview = preview && valid && fits && content ? next : value;
    update(field);
  }
  for (const tools of all(".xn-tools")) {
    const field = document.getElementById(tools.dataset.for);
    const button = tools.querySelector('[data-tag="color"]');
    const panel = document.getElementById(button.getAttribute("aria-controls"));
    const picker = panel.querySelector('[type="color"]');
    const hex = panel.querySelector(".xn-hex");
    let pressed;
    tools.addEventListener("pointerdown", () => { pressed = selection(field); });
    tools.addEventListener("click", e => {
      const btn = e.target.closest("[data-tag]");
      if (!btn) return;
      const range = e.detail && pressed && pressed.value === field.value ? pressed : selection(field);
      pressed = null;
      if (btn === button && !panel.hidden) return closePalette(true);
      closePalette();
      field.nextElementSibling.hidden = true;
      const text = range.value.slice(range.start, range.end);
      if (btn.dataset.tag === "bold") return edit(range, "<strong>", text || "强调内容", "</strong>");
      if (btn.dataset.tag === "link") return edit(range, '<a href="/">', text || "访问首页", "</a>", "/");
      palette = {panel, button, originalRange: range, ...colorRange(range)};
      panel.hidden = false;
      button.setAttribute("aria-expanded", "true");
      hex.value = (palette.initial || picker.value).toUpperCase();
      chooseColor(hex.value, false, false);
    });
    panel.addEventListener("click", e => {
      if (e.target.matches("[data-swatch]")) chooseColor(e.target.dataset.swatch, true);
      if (e.target.matches(".xn-apply")) chooseColor(hex.value, true);
      if (e.target.matches(".xn-cancel")) closePalette(true);
    });
    function pick() {
      if (!palette || palette.panel !== panel) return;
      hex.value = picker.value.toUpperCase();
      chooseColor(picker.value);
    }
    picker.addEventListener("input", pick);
    picker.addEventListener("change", pick);
    hex.addEventListener("input", () => chooseColor(hex.value));
    hex.addEventListener("keydown", e => {
      if (e.key === "Enter") {
        e.preventDefault();
        chooseColor(hex.value, true);
      }
    });
  }
  document.addEventListener("keydown", e => {
    if (palette && e.key === "Escape") {
      e.preventDefault();
      closePalette(true);
    }
  });
  document.addEventListener("click", e => {
    if (palette && !palette.panel.contains(e.target) && e.target !== palette.button &&
        !e.target.closest("#xn-preview,#xn-mobile")) closePalette();
  });

  // Parse in an inert document. Never inject the administrator's HTML into
  // this document. The sandbox has neither script nor same-origin permission.
  function showHtml(content) {
    if (lastHtml === content) return;
    lastHtml = content;
    const doc = document.implementation.createHTMLDocument("");
    const template = doc.createElement("template");
    template.innerHTML = content;
    template.content.querySelectorAll(
      "script,meta,link,base,iframe,frame,object,embed,portal,template,svg,math,video,audio,source"
    ).forEach(n => n.remove());
    template.content.querySelectorAll("*").forEach(node => {
      for (const attr of Array.from(node.attributes)) {
        if (/^(on|href$|srcdoc$|target$|action$|formaction$|autofocus$|ping$|srcset$|background$)/i.test(attr.name) ||
            (attr.name === "src" && !/^data:image\/(?:png|gif|jpe?g|webp);base64,/i.test(attr.value))) {
          node.removeAttribute(attr.name);
        }
      }
    });
    frame.srcdoc = '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">' +
      '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; img-src data:; base-uri \'none\'; form-action \'none\'">' +
      '<style>body{margin:0;color:#394757;font:15px/1.85 system-ui,sans-serif;overflow-wrap:anywhere}a{color:#087773}img{max-width:100%}body>:first-child{margin-top:0}</style>' +
      '</head><body inert>' + template.innerHTML + '</body></html>';
  }

  function selectEditor(active) {
    tabs.forEach(btn => {
      btn.setAttribute("aria-pressed", String(btn === active));
      document.getElementById(btn.getAttribute("aria-controls")).hidden = btn !== active;
    });
    showCount();
  }
  function showCount() {
    const textOpen = !find("#xn-text").hidden;
    const items = textOpen ? parts.filter(el => el.dataset.part !== "footer") : rows;
    const total = items.filter(el => el.querySelector(".xn-switch").checked).length;
    find("#xn-count").textContent = "已开启 " + total + " / " + items.length + (textOpen ? " 段" : "");
  }
  tabs.forEach(btn => btn.addEventListener("click", () => selectEditor(btn)));
  selectEditor(tabs.find(btn => btn.getAttribute("aria-pressed") === "true"));

  devices.forEach(btn => btn.addEventListener("click", () => {
    devices.forEach(item => item.setAttribute("aria-pressed", String(item === btn)));
    find(".xn-stage").dataset.size = btn.dataset.size;
  }));

  function showMobilePreview(show, scroll) {
    form.classList.toggle("xn-show", show);
    mobile.setAttribute("aria-expanded", String(show));
    mobile.textContent = show ? "继续编辑" : "查看预览";
    if (scroll) {
      form.scrollIntoView({block: "start"});
      mobile.focus({preventScroll: true});
    }
  }
  mobile.addEventListener("click", () => showMobilePreview(!form.classList.contains("xn-show"), true));
  if (narrow.addEventListener) narrow.addEventListener("change", () => showMobilePreview(false, false));

  function update(target) {
    const visual = find('[name="announcement_mode"]:checked').value === "visual";
    const on = find("#xn-enabled").checked;
    const mode = visual ? "可视化公告" : "手写 HTML";
    find("#xn-visual").hidden = !visual;
    find("#xn-html").hidden = visual;
    display.hidden = !visual;
    find("#xn-state").textContent = on
      ? (visual ? "可切换分组预览，不会复制号码或跳转。" : "仅预览静态内容，保存后请在首页核对。")
      : "首页弹窗已关闭，仍可编辑和预览。";
    find(".xn-dot").classList.toggle("is-off", !on);
    find("#xn-change").textContent = (dirty ? "保存后" : "当前") + (on ? "仅显示" + mode : "不弹出公告");
    clearTimeout(htmlTimer);
    const code = find("#xn-code").value;
    frame.hidden = visual || !code.trim();
    empty.hidden = visual || !!code.trim();
    if (!visual) {
      if (code.trim()) htmlTimer = setTimeout(() => showHtml(code), 140);
      return;
    }

    const draft = {contacts: {}, formatted: []};
    for (const field of textFields) {
      const key = field.dataset.xnKey;
      draft[key] = (palette && palette.range.field === field ? palette.preview : field.value).trim();
      // Match xgpNoticeEdited: a legacy literal stays literal until edited.
      if (field.hasAttribute("data-formatted") && draft[key].includes("<") &&
          (field.dataset.formatted === "1" || draft[key] !== field.defaultValue.trim())) {
        draft.formatted.push(key);
      }
    }
    for (const part of parts) {
      const enabled = part.querySelector(".xn-switch").checked;
      draft[part.dataset.part + "Enabled"] = enabled;
      // Hide the editor, not its form controls: disabled sections are still saved.
      part.querySelector(".xn-part-fields").hidden = !enabled;
      part.querySelector(".xn-tools").hidden = !enabled;
      const hint = part.querySelector(".xn-off");
      hint.hidden = enabled;
      if (!enabled) {
        const filled = Array.from(part.querySelectorAll("[data-xn-key]")).some(field => field.value.trim());
        hint.textContent = filled ? "已关闭，内容已保留" : "未开启";
      }
    }
    draft.title = draft.title || form.dataset.title;
    let pane = Number(display.dataset.pane || 0);
    for (const row of rows) {
      const key = row.dataset.contact;
      const enabled = row.querySelector(".xn-switch").checked;
      const fields = row.querySelectorAll(".xn-field");
      const value = fields[0].value.trim();
      const link = fields[1] ? fields[1].value.trim() : "";
      const hint = row.querySelector(".xn-off");
      hint.hidden = enabled;
      hint.textContent = value || link ? "已关闭，保留原内容" : "未开启";
      row.querySelector(".xn-inputs").hidden = !enabled;
      row.classList.toggle("is-off", !enabled);
      if (target && row.contains(target)) pane = ["group", "chat", "channel"].includes(key) ? 1 : 0;
      if (!enabled) continue;
      const contact = {enabled, value};
      if (key === "group") contact.link = link;
      if (key === "qq") contact.chat = row.querySelector(".xn-check [type=checkbox]").checked;
      draft.contacts[key] = contact;
    }
    showCount();
    window.xgpRenderAnnouncement(display, draft, true, pane);
    // Keep the changed section in view on short screens without scrolling the form.
    if (target && !narrow.matches) {
      const scroll = find(".xn-content");
      const row = target.closest("[data-contact]");
      const part = target.closest("[data-part]");
      const section = row ? "contacts" : part && part.dataset.part;
      const block = display.querySelector(".sn-" + (section === "footer" ? "foot" : section || "top"));
      if (block) {
        const box = block.getBoundingClientRect();
        const view = scroll.getBoundingClientRect();
        if (box.top < view.top || box.bottom > view.bottom) scroll.scrollTop += box.top - view.top - 14;
      }
    }
  }

  form.addEventListener("input", e => {
    if (e.target.closest(".xn-palette")) return;
    closePalette();
    if (e.target.matches("textarea[data-formatted]")) e.target.nextElementSibling.hidden = true;
    dirty = snapshot() !== original;
    update(e.target);
  });
  form.addEventListener("submit", () => { dirty = false; });
  window.addEventListener("beforeunload", e => {
    if (dirty) { e.preventDefault(); e.returnValue = ""; }
  });
  form.classList.add("xn-ready");
  update(null);
  window.addEventListener("pageshow", () => update(null));
})();
