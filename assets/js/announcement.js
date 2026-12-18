// One renderer for both the homepage and the non-navigating admin preview.
(function () {
  "use strict";

  const tags = new Set(["strong", "b", "em", "i", "u", "s", "del", "small", "span", "font",
    "mark", "code", "br", "p", "div", "ul", "ol", "li", "a"]);
  const skip = new Set(["script", "style", "template", "noscript", "iframe", "object", "embed",
    "head", "title", "textarea", "select", "button", "audio", "video", "picture", "canvas"]);
  const blocks = new Set(["p", "div", "ul", "ol", "li"]);

  function noticeUrl(value) {
    const raw = (value || "").trim();
    if (!/^(?:https:\/\/[^/]|\/(?!\/))/i.test(raw) || /[\s\\\x00-\x1f\x7f]/.test(raw)) return "";
    try {
      const url = new URL(raw, location.origin);
      if (url.username || url.password) return "";
      if (raw.startsWith("/")) return url.origin === location.origin ? url.href : "";
      return url.protocol === "https:" ? url.href : "";
    } catch (_) { return ""; }
  }

  function setColor(node, property, raw) {
    // A literal colour only: no variables, URLs or other CSS declarations.
    const color = (raw || "").trim();
    if (/^(?:#[a-f0-9]{3,8}|[a-z]+|(?:rgba?|hsla?)\([0-9.,% +\/-]+\))$/i.test(color)) {
      node.style[property] = color;
    }
  }

  // Parse into an inert template. Only newly created text and approved nodes
  // enter the page. No attributes, IDs, events or subtrees are copied wholesale.
  function appendMarkup(parent, source, preview) {
    const template = document.createElement("template");
    template.innerHTML = source;
    function copy(from, into, depth) {
      for (const child of from.childNodes) {
        if (child.nodeType === Node.TEXT_NODE) {
          const prev = child.previousSibling && child.previousSibling.localName;
          const next = child.nextSibling && child.nextSibling.localName;
          let text = child.data;
          // Source indentation between paragraphs is not a second line break.
          if (prev === "br") text = text.replace(/^[ \t]*\n/, "");
          if (blocks.has(prev) || blocks.has(next)) {
            if (blocks.has(prev)) text = text.trimStart();
            if (blocks.has(next)) text = text.trimEnd();
          }
          into.append(text);
          continue;
        }
        if (child.nodeType !== Node.ELEMENT_NODE || child.namespaceURI !== "http://www.w3.org/1999/xhtml") continue;
        const tag = child.localName;
        if (skip.has(tag) || depth >= 32) continue;
        if (!tags.has(tag)) {
          copy(child, into, depth + 1);
          continue;
        }
        const href = tag === "a" ? noticeUrl(child.getAttribute("href")) : "";
        const out = document.createElement(tag === "font" || (tag === "a" && !href) ? "span" : tag);
        if (href) {
          if (preview) {
            out.setAttribute("aria-disabled", "true");
          } else {
            out.href = href;
            out.target = "_blank";
            out.rel = "noopener noreferrer";
          }
        }
        setColor(out, "color", child.style.color || (tag === "font" ? child.getAttribute("color") : ""));
        setColor(out, "backgroundColor", child.style.backgroundColor);
        if (/^(bold|[1-9]00)$/.test(child.style.fontWeight)) out.style.fontWeight = child.style.fontWeight;
        if (child.style.fontStyle === "italic") out.style.fontStyle = "italic";
        if (child.style.textDecorationLine === "underline") out.style.textDecorationLine = "underline";
        copy(child, out, depth + 1);
        into.append(out);
      }
    }
    copy(template.content, parent, 0);
  }

  function render(root, draft, preview = false, preferredPane = 0) {
    const items = draft.contacts || {};
    function copyBlock(key, cls) {
      const node = el("div", cls);
      const value = draft[key] || "";
      if (Array.isArray(draft.formatted) && draft.formatted.includes(key) && value.includes("<")) {
        appendMarkup(node, value, preview);
      } else node.textContent = value;
      return node;
    }
    const banner = el("div", "sn-top");
    banner.append(icon("fa-brands fa-apple"));
    if (draft.greeting) banner.append(el("div", "", draft.greeting));
    banner.append(el("strong", "", draft.title));
    root.replaceChildren(banner);
    ["activation", "order", "extra"].forEach(key => {
      if (draft[key + "Enabled"] === false) return;
      const title = draft[key + "Title"];
      const body = draft[key + "Text"];
      if (!title && !body) return;
      const block = el("div", "sn-block sn-" + key);
      if (title) block.append(el("h4", "", title));
      if (body) block.append(copyBlock(key + "Text", "sn-body"));
      root.append(block);
    });
    const host = el("div", "sn-contacts");
    root.append(host);
    if (draft.footerEnabled !== false && draft.footer) root.append(copyBlock("footer", "sn-foot"));

    function el(tag, cls, text) {
      const n = document.createElement(tag);
      n.className = cls;
      if (text) n.textContent = text;
      if (tag === "button") n.type = "button";
      return n;
    }
    function icon(cls) {
      const i = el("i", cls);
      i.setAttribute("aria-hidden", "true");
      return i;
    }
    function read(key) {
      return String(items[key] && items[key].value || "").trim();
    }
    function link(raw, qq) {
      if (!raw || !/^https:\/\//i.test(raw) || /[\s\\]/.test(raw)) return "";
      try {
        const u = new URL(raw.replace(/&amp;/g, "&"));
        const domains = qq ? ["qm.qq.com", "qun.qq.com"] : ["t.me"];
        if (!domains.includes(u.hostname) || u.port || u.username || u.password || u.pathname === "/") return "";
        return u.href;
      } catch (e) {
        return "";
      }
    }

    // 由用户点击整行触发 QQ 会话，不自动发消息。
    function chatUrl(number) {
      if (!/^[1-9][0-9]{4,11}$/.test(number)) return "";
      const mobile = /Android|iPhone|iPad|iPod|Mobile/i.test(navigator.userAgent) ||
        (navigator.platform === "MacIntel" && navigator.maxTouchPoints > 1);
      const site = encodeURIComponent(location.hostname);
      if (mobile) {
        return "mqqwpa://im/chat?chat_type=wpa&uin=" + number +
          "&version=1&src_type=web&web_src=" + site;
      }
      return "tencent://message/?uin=" + number + "&Site=" + site + "&Menu=yes";
    }

    // 为不能使用系统剪贴板 API 的浏览器提供复制方式。
    function legacyCopy(value) {
      const f = document.createElement("input");
      f.value = value;
      f.readOnly = true;
      f.style.cssText = "position:fixed;top:0;left:0;opacity:0;font-size:16px";
      const prev = document.activeElement;
      document.body.appendChild(f);
      try {
        f.focus();
        f.select();
        f.setSelectionRange(0, value.length);
        return !!document.execCommand("copy");
      } catch (e) {
        return false;
      } finally {
        f.remove();
        if (prev && prev.focus) prev.focus({preventScroll:true});
      }
    }

    async function copy(value) {
      try {
        await navigator.clipboard.writeText(value);
        return true;
      } catch (e) {
        return legacyCopy(value);
      }
    }

    function actionText(badge, text, glyph) {
      badge.textContent = text;
      badge.append(icon(glyph));
    }

    function bindCopy(row, value, badge, label, glyph, opens) {
      let timer, sequence = 0;
      badge.setAttribute("aria-live", "polite");
      function reset() {
        row.classList.remove("sn-done", "sn-failed");
        actionText(badge, label, glyph);
      }
      /* 复制在点击时立即发起；跳转使用原链接，不延时、不重复唤起。 */
      row.addEventListener("click", function () {
        const current = ++sequence;
        clearTimeout(timer);
        copy(value).then(ok => {
          if (sequence !== current) return;
          row.classList.remove("sn-done", "sn-failed");
          row.classList.add(ok ? "sn-done" : "sn-failed");
          actionText(badge, ok ? "复制成功" : "复制失败", ok ? "fa-solid fa-check" : "fa-solid fa-circle-exclamation");
          timer = setTimeout(reset, 3000);
          if (!ok && !opens) window.prompt("请手动复制号码", value);
        });
      });
    }

    const definitions = [
      ["wx", "客服微信", "fa-brands fa-weixin", "复制微信"],
      ["qq", "客服 QQ", "fa-brands fa-qq", "发起私聊"],
      ["dm", "TG 私信", "fa-brands fa-telegram", "打开私聊"],
      ["group", "QQ 交流群", "fa-solid fa-user-group", "申请入群"],
      ["chat", "TG 交流群", "fa-solid fa-comments", "查看群组"],
      ["channel", "TG 订阅频道", "fa-solid fa-bullhorn", "查看频道"]
    ];
    const panes = [el("div", "sn-pane"), el("div", "sn-pane")];
    definitions.forEach(([key, name, markIcon, action], index) => {
      const raw = read(key);
      if (!items[key] || !items[key].enabled) return;
      let num = "", url = "", label = action;
      if (key === "wx") {
        num = raw;
      } else if (key === "qq") {
        if (/^[0-9]+$/.test(raw)) num = raw;
        if (items.qq.chat !== false) url = chatUrl(num);
        if (!url) label = "复制号码";
      } else if (key === "group") {
        if (/^[0-9]+$/.test(raw)) num = raw;
        url = link(items.group.link, true);
        if (!url) label = "复制群号";
      } else {
        url = link(raw.startsWith("@") ? "https://t.me/" + raw.slice(1) : raw, false);
      }
      const ready = !!(url || num);
      const row = el(url ? "a" : num ? "button" : "div", "sn-row sn-" + key);
      const mark = el("span", "sn-mark");
      mark.append(icon(markIcon));
      const info = el("span", "sn-info");
      info.append(el("span", "sn-name", name));
      if (num) info.append(el("span", "sn-value", num));
      const badge = el("span", "sn-act");
      const glyph = url ? "fa-solid fa-arrow-up-right-from-square" :
        num ? "fa-regular fa-copy" : "fa-solid fa-circle-info";
      actionText(badge, ready ? label : "尚未设置", glyph);
      row.append(mark, info, badge);

      if (url && !preview) {
        row.href = url;
        row.target = key === "qq" ? "_self" : "_blank";
        row.rel = "noopener noreferrer";
      }
      if (preview) row.tabIndex = -1;
      if (!ready) row.setAttribute("aria-disabled","true");
      if (num) {
        row.setAttribute("aria-label", name + " " + num + "，" + (url ? "复制号码并" : "") + label);
        if (!preview) bindCopy(row, num, badge, label, glyph, !!url);
      }
      panes[index < 3 ? 0 : 1].append(row);
    });

    // 最多三个入口时直接展示；四个及以上按用途切换，每页最多三项。
    if (panes[0].childElementCount + panes[1].childElementCount <= 3)
      panes[0].append(...Array.from(panes[1].children));
    const shown = panes.filter(p => p.childElementCount);
    if (!shown.length) return;
    if (shown.length === 2) {
      const tabs = el("div", "sn-tabs");
      tabs.setAttribute("role", "tablist");
      tabs.setAttribute("aria-label", "联系方式");
      const buttons = ["联系客服", "群组与频道"].map((name, i) => {
        const b = el("button", "", name);
        b.id = "sn-tab-" + i;
        b.setAttribute("role", "tab");
        panes[i].id = "sn-pane-" + i;
        panes[i].setAttribute("role", "tabpanel");
        panes[i].setAttribute("aria-labelledby", b.id);
        b.setAttribute("aria-controls", panes[i].id);
        b.onclick = () => select(i);
        b.onkeydown = e => {
          if (!["ArrowLeft", "ArrowRight", "Home", "End"].includes(e.key)) return;
          e.preventDefault();
          const next = e.key === "Home" ? 0 : e.key === "End" ? 1 : 1 - i;
          select(next);
          buttons[next].focus();
        };
        tabs.append(b);
        return b;
      });
      function select(active) {
        root.dataset.pane = String(active);
        buttons.forEach((b, i) => {
          b.setAttribute("aria-selected", String(i === active));
          b.tabIndex = i === active ? 0 : -1;
          panes[i].hidden = i !== active;
        });
      }
      host.append(tabs);
      select(preferredPane === 1 ? 1 : 0);
    }
    host.append(...shown);
    if (draft.footerEnabled !== false && !draft.footer && host.querySelectorAll(".sn-row").length === 1 && host.querySelector("button.sn-wx")) {
      host.append(el("div", "sn-tip", "点击复制微信号，添加时请备注「软件源」"));
    }
  }

  window.xgpRenderAnnouncement = render;
  const root = document.querySelector("#src-news[data-notice]");
  if (root) render(root, JSON.parse(root.dataset.notice));
})();
