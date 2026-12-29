// Each navigation owns one short-lived page nonce, shared across its placements.
(() => {
    const { host, rules, units, local } = CONFIG;
    document.currentScript?.remove();
    if (
        location.hostname.replace(/^www\./, "") !== host ||
        window.__rbNetwork ||
        !window.IntersectionObserver
    )
        return;
    window.__rbNetwork = true;
    const api = "https://api.reklam.biz";
    const endpoint = local ? "/rb-public" : api + "/api";
    function mount(anchor, index, rail, page, original) {
        const box = document.createElement("aside");
        box.id = index === 0 ? "rb-placement" : "rb-placement-" + index;
        box.dataset.rbSlot = index;

        box.style.cssText =
            "clear:both;display:block;grid-column:1/-1;box-sizing:border-box;width:100%;max-width:970px;min-width:0;margin:18px auto;flex:none;position:relative";
        const root = box.attachShadow({ mode: "open" });
        const lang = document.documentElement.lang.split("-")[0];
        const label = { az: "Reklam", ru: "Реклама" }[lang] || "Advertisement";
        box.setAttribute("aria-label", label);
        const style = document.createElement("style");
        style.textContent =
            "a{display:block;width:100%;margin:auto;}a:focus-visible{outline:3px solid #4677d7;outline-offset:2px}img{width:100%;height:auto;display:block;border-radius:5px}small{display:block;font:11px/18px Arial,sans-serif;text-align:right;letter-spacing:0;color:inherit;opacity:.82}small a{width:fit-content;margin:0 0 0 auto;color:inherit;text-decoration:none}small a:hover{text-decoration:underline}";
        style.textContent += "img.mobile{height:100px;object-fit:cover}";
        root.append(style);
        const options = {
            credentials: "omit",
            referrerPolicy: "origin",
            cache: "no-store",
        };
        let observer, view, timeout, controller, resize;
        let stopped = false;
        function stop() {
            stopped = true;
            observer?.disconnect();
            resize?.disconnect();

            view?.disconnect();
            clearTimeout(timeout);
            controller?.abort();
            document.removeEventListener("visibilitychange", measure);
            box.remove();
        }
        let token,
            visible = false,
            ready = false;
        function send(kind) {
            return fetch(endpoint + "/track/" + kind, {
                ...options,
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({ token }),
                keepalive: true,
            }).then(
                (r) => r.ok,
                () => false,
            );
        }
        function measure() {
            clearTimeout(timeout);
            if (!visible || document.hidden || !box.isConnected || !ready)
                return;
            timeout = setTimeout(() => {
                if (
                    document.hidden ||
                    !box.isConnected ||
                    !visible ||
                    key() !== original
                )
                    return;
                ready = false;
                view.disconnect();
                document.removeEventListener("visibilitychange", measure);
                void send("viewable");
            }, 1000);
        }
        async function load(format) {
            controller = new AbortController();
            const timer = setTimeout(() => controller.abort(), 8000);
            try {
                const response = await fetch(
                    endpoint +
                        "/serve?unit=" +
                        unit +
                        (page ? "&page=" + page : ""),
                    { ...options, signal: controller.signal },
                );
                if (!response.ok) return stop();
                const data = await response.json(),
                    ad = data.ad;
                if (
                    !ad ||
                    !data.token ||
                    data.unit_id !== unit ||
                    ad.format !== "banner_" + format
                )
                    return stop();
                const url = new URL(ad.image_url),
                    click = new URL(ad.click_url);
                if (
                    click.origin !== api ||
                    !click.pathname.startsWith("/api/track/click/") ||
                    url.protocol !== "https:"
                )
                    return stop();
                if (
                    local &&
                    (url.origin !== api ||
                        !/^\/storage\/(ads|banners)\/[\w.-]+\.(png|jpe?g|webp)$/i.test(
                            url.pathname,
                        ))
                )
                    return stop();
                if (controller.signal.aborted || key() !== original)
                    return stop();
                const image = new Image();
                image.alt = ad.title || label;
                image.referrerPolicy = "no-referrer";
                // Portfolio artwork is exported at 2x for each column width.
                // Unrelated advertisers keep the image they supplied.
                const src = local ? "/rb-public" + url.pathname : url.href;
                const art = format === "320x50" && url.origin === api &&
                    url.pathname.match(/^\/storage\/ads\/rb26-([a-z-]+)-320x50\.webp$/);
                const widths = [260, 300, 340, 380, 420, 460, 480];
                const nearest = () => {
                    const width = box.clientWidth;
                    return widths.reduce((a, b) => Math.abs(b - width) < Math.abs(a - width) ? b : a);
                };
                const variant = width => (local ? "/rb-public" : api) +
                    "/storage/ads/rb100-" + art[1] + "-" + width + "x100.webp";
                let selected = art && nearest();
                image.src = selected ? variant(selected) : src;
                try {
                    await image.decode();
                } catch (err) {
                    if (!selected || stopped) throw err;
                    selected = null;
                    image.src = src;
                    await image.decode();
                }
                if (
                    !box.isConnected ||
                    !box.offsetWidth ||
                    key() !== original ||
                    controller.signal.aborted
                )
                    return stop();
                if (
                    !image.naturalWidth ||
                    Math.abs(image.naturalWidth / image.naturalHeight -
                        (selected ? selected / 100 : w / h)) >
                        0.1
                )
                    return stop();
                const link = document.createElement("a");
                link.href = click.href;
                link.target = "_blank";
                link.rel = "sponsored noopener noreferrer";
                link.append(image);
                if (selected) {
                    image.className = "mobile";
                    if (window.ResizeObserver) {
                        resize = new ResizeObserver(() => {
                            if (!box.clientWidth || stopped || selected === nearest()) return;
                            const width = nearest();
                            const next = new Image();
                            next.referrerPolicy = "no-referrer";
                            next.src = variant(width);
                            next.decode().then(() => {
                                if (!stopped && width === nearest() && next.naturalWidth === width * 2 &&
                                    next.naturalHeight === 200) {
                                    selected = width;
                                    image.src = next.src;
                                }
                            }).catch(() => {}); // Keep the last complete image.
                        });
                        resize.observe(box);
                    }
                }
                if (data.proof) {
                    let sent = false;
                    const activate = (event) => {
                        if (
                            sent ||
                            !event.isTrusted ||
                            (event.type === "auxclick" && event.button !== 1)
                        )
                            return;
                        sent = true;
                        void fetch(endpoint + "/track/activation", {
                            ...options,
                            method: "POST",
                            keepalive: true,
                            body: new URLSearchParams({
                                token: data.token,
                                proof: data.proof,
                            }),
                        }).catch(() => {});
                    };
                    link.addEventListener("click", activate);
                    link.addEventListener("auxclick", activate);
                }
                const credit = document.createElement("small");
                const info = document.createElement("a");
                info.href = "https://reklam.biz/";
                info.target = "_blank";
                info.rel = "noopener noreferrer";
                info.textContent = lang === "az" ? "Reklam.biz"
                    : lang === "ru" ? "Реклама от Reklam.biz" : "Ad by Reklam.biz";
                credit.append(info);
                placeholder.replaceWith(link, credit);
                token = data.token;

                view = new IntersectionObserver(
                    ([entry]) => {
                        visible = entry.intersectionRatio >= 0.5;
                        measure();
                    },
                    { threshold: [0, 0.5] },
                );
                document.addEventListener("visibilitychange", measure);
                view.observe(link);
                ready = await send("impression");
                measure();
            } catch {
                stop();
            } finally {
                clearTimeout(timer);
            }
        }
        if (rail) anchor.append(box);
        else anchor.after(box);
        const format = rail
            ? "300x250"
            : innerWidth >= 768 && box.clientWidth >= 590
              ? "728x90"
              : "320x50";
        const unit =
            units[(rail ? "rail:" : index ? index + 1 + ":" : "") + format];
        const [w, h] = format.split("x").map(Number);
        if (!unit || box.clientWidth < 240) {
            stop();
            return;
        }
        // Keep the original unit and aspect ratio while filling the publisher column.
        if (format !== "728x90") {
            box.style.maxWidth = !rail && innerWidth < 768 ? "480px" : w + "px";
        }
        // Reserve the scaled banner and credit even if the container resizes before load.
        const placeholder = document.createElement("div");
        if (format === "320x50") placeholder.style.height = "100px";
        else placeholder.style.aspectRatio = w + " / " + h;
        placeholder.style.paddingBottom = "18px";
        root.append(placeholder);
        observer = new IntersectionObserver(
            (entries) => {
                if (
                    entries.some((e) => e.isIntersecting) &&
                    box.isConnected &&
                    key() === original &&
                    box.offsetWidth
                ) {
                    observer.disconnect();
                    void load(format);
                }
            },
            { rootMargin: "250px" },
        );
        observer.observe(box);
        return { anchor, box, stop, rail, get stopped() { return stopped; } };
    }
    // Ignore marketing parameters and fragments. Never send search terms to delivery.
    function key() {
        const params = new URLSearchParams(location.search);
        return (
            (host === "livescore.az" && location.pathname === "/" ? "/today" : location.pathname) +
            "?" +
            ["page", "map", "xerite", "view", "saved"]
                .filter((k) => params.has(k))
                .map((k) => k + "=" + params.get(k))
                .join("&")
        );
    }
    const visible = (el) =>
        el.offsetWidth > 0 &&
        el.getBoundingClientRect().height > 0 &&
        !el.closest(
            "form,dialog,[hidden],[aria-hidden=true],header,footer,nav,[role=dialog],[data-rb-slot]",
        );
    function candidates(rule, mobile) {
        const list = [];
        if (!mobile && innerWidth >= 1024 && rule.rail) {
            const side = document.querySelector(rule.rail);
            if (
                side &&
                visible(side) &&
                side.clientWidth >= 285 &&
                !side.matches("form") &&
                (host !== "yaxin.az" || document.getElementById("menyu"))
            )
                list.push({ anchor: side, rail: true });
        }
        function add(anchor) {
            if (anchor && visible(anchor)) list.push({ anchor, rail: false });
        }
        if (rule.grid) {
            for (const grid of document.querySelectorAll(rule.grid)) {
                if (!visible(grid)) continue;
                const cards = [...grid.children].filter(
                    (e) =>
                        !e.matches(
                            "script,style,template,[data-rb-slot],button,h2,h3",
                        ) && visible(e),
                );
                if (cards.length < 5) continue;
                // Derive row ends from actual card positions, including responsive auto-fit grids.
                let target = mobile ? 6 : 8;
                for (let i = 1; i < cards.length; i++) {
                    if (
                        i >= target &&
                        Math.abs(
                            cards[i].getBoundingClientRect().top -
                                cards[i - 1].getBoundingClientRect().top,
                        ) > 4
                    ) {
                        add(cards[i - 1]);
                        target = i + (mobile ? 10 : 12);
                        if (list.length >= rule.max) break;
                    }
                }
                break;
            }
        }
        if (rule.prose) {
            const article = document.querySelector(rule.prose);
            let length = 0;
            for (const p of article?.querySelectorAll(":scope > p") || []) {
                length += p.textContent.trim().length;
                if (length >= 900 && p.nextElementSibling) {
                    add(p);
                    length = 0;
                }
            }
        }
        if (rule.after) {
            const anchors = [...document.querySelectorAll(rule.after)].filter(
                visible,
            );
            for (const el of anchors.slice(rule.skip || 0)) {
                if (
                    host === "yaxin.az" &&
                    el.id === "rey" &&
                    !document.getElementById("menyu")
                )
                    continue;
                if (rule.prose && el.textContent.trim().length < 400) continue;
                add(el);
            }
        }
        return list;
    }
    let current,
        page,
        scheduled = false,
        slots = [],
        rule;
    let attempts = 0;
    function reconcile() {
        scheduled = false;
        if (key() !== current) {
            for (const s of slots) s.stop();
            slots = [];
            attempts = 0;
            current = key();
            page = globalThis.crypto?.randomUUID?.();
            rule = rules.find((r) =>
                new RegExp("^/" + r.path + "$").test(location.pathname),
            );
        }
        const params = new URLSearchParams(location.search);
        if (
            !rule ||
            ["map", "xerite", "saved"].some((k) => params.has(k)) ||
            ["map", "xerite"].includes(params.get("view"))
        )
            return;
        const mobile = innerWidth < 768,
            limit = mobile ? rule.mobile : rule.max;
        // Score updates replace or reorder league nodes. Move the original
        // placement so a refresh never issues another impression or auction.
        const leagues = rule.scores && slots.length
            ? [...document.querySelectorAll(".az-score-page .ux-league")].filter(visible)
            : [];
        slots = slots.filter((s) => {
            if (s.stopped) return false;
            if (rule.scores && s.anchor.matches(".ux-league") &&
                Number(s.box.dataset.rbSlot) < limit) {
                const anchor = leagues[s.leagueIndex];
                if (!anchor) {
                    s.box.remove();
                    return true;
                }
                if (anchor.nextElementSibling !== s.box) anchor.after(s.box);
                s.anchor = anchor;
            }
            if (
                !s.box.isConnected ||
                !s.anchor.isConnected ||
                !s.box.offsetWidth ||
                !visible(s.anchor) ||
                (s.rail && innerWidth < 1024) ||
                Number(s.box.dataset.rbSlot) >= limit
            ) {
                s.stop();
                return false;
            }
            return true;
        });
        if (attempts >= limit) return;
        for (const { anchor, rail } of candidates(rule, mobile)) {
            if (anchor.closest("a,button,table,ul,ol") && !anchor.matches("a"))
                continue;
            if (attempts >= limit) break;
            const bottom = anchor.getBoundingClientRect().bottom;
            if (anchor.closest(".v-visit,.offerSide") && !rail) continue;
            if (
                bottom + scrollY < 220 ||
                slots.some(
                    (s) =>
                        s.anchor === anchor ||
                        Math.abs(s.box.getBoundingClientRect().top - bottom) <
                            (mobile ? 560 : 440),
                )
            )
                continue;
            const index = attempts++;
            const item = mount(anchor, index, rail, page, current);
            if (item && rule.scores && anchor.matches(".ux-league")) {
                item.leagueIndex = [...document.querySelectorAll(".az-score-page .ux-league")]
                    .filter(visible).indexOf(anchor);
            }
            if (item) slots.push(item);
        }
    }
    function schedule() {
        if (!scheduled) {
            scheduled = true;
            requestAnimationFrame(reconcile);
        }
    }
    function start() {
        new MutationObserver(schedule).observe(document.body, {
            subtree: true,
            childList: true,
            ...(host === "livescore.az" ? { attributes: true, attributeFilter: ["hidden"] } : {}),
        });
        for (const event of ["popstate", "resize", "pageshow"])
            addEventListener(event, schedule);
        for (const method of ["pushState", "replaceState"]) {
            const original = history[method];
            history[method] = function (...args) {
                const result = original.apply(this, args);
                schedule();
                return result;
            };
        }
        schedule();
    }
    if (document.readyState === "complete") start();
    else addEventListener("load", start, { once: true });
})();
