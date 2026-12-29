(function () {
    "use strict";
    var script = document.currentScript;
    if (!script) return;
    var origin = new URL(script.src).origin;
    var api = origin + "/api";
    if (window.ReklamAds) {
        window.ReklamAds.init();
        return;
    }
    var page =
        window.crypto && window.crypto.randomUUID
            ? window.crypto.randomUUID()
            : "";
    function listen(frame, data) {
        if (!data.proof) return;
        var link = frame.querySelector("a"),
            sent = false;
        function activate(event) {
            if (
                sent ||
                !event.isTrusted ||
                (event.type === "auxclick" && event.button !== 1)
            )
                return;
            sent = true;
            var body = new URLSearchParams({
                token: data.token,
                proof: data.proof,
            });
            fetch(api + "/track/activation", {
                method: "POST",
                body: body,
                credentials: "omit",
                keepalive: true,
            }).catch(function () {});
        }
        if (link) {
            link.addEventListener("click", activate);
            link.addEventListener("auxclick", activate);
        }
    }
    var ready;
    function renderer() {
        if (window.ReklamRenderer) return Promise.resolve();
        if (!ready)
            ready = new Promise(function (resolve, reject) {
                var s = document.createElement("script");
                s.src = origin + "/ad-renderer.js";
                s.onload = resolve;
                s.onerror = reject;
                document.head.appendChild(s);
            });
        return ready;
    }
    function send(kind, token) {
        return fetch(api + "/track/" + kind, {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({ token: token }),
            keepalive: true,
            credentials: "omit",
        }).catch(function () {});
    }
    function observe(frame, token) {
        if (!window.IntersectionObserver) return;
        var timer = null,
            visible = false,
            done = false;
        function update() {
            clearTimeout(timer);
            if (visible && !document.hidden && !done && frame.isConnected)
                timer = setTimeout(function () {
                    if (!frame.isConnected || document.hidden) return;
                    done = true;
                    send("viewable", token);
                    observer.disconnect();
                    document.removeEventListener("visibilitychange", update);
                }, 1000);
        }
        var observer = new IntersectionObserver(
            function (entries) {
                visible = entries[0].intersectionRatio >= 0.5;
                update();
            },
            { threshold: [0, 0.5, 1] },
        );
        observer.observe(frame);
        document.addEventListener("visibilitychange", update);
    }
    // The two original publishers have hardcoded desktop and drawer copies.
    // Plan once and reuse their registered formats. Other embeds stay independent.
    var publisher = location.hostname.replace(/^www\./, "");
    var portfolio = publisher === "football.biz" || publisher === "bugun.az";
    var planned = false;
    function legacySlots(markers) {
        if (planned || !markers.length) return [];
        planned = true;
        var football = publisher === "football.biz",
            mobile = innerWidth < 768;
        var path = location.pathname.replace(/^\/|\/$/g, "");
        var allowed = football
            ? /^(?:leagues(?:\/[a-z0-9-]+)*|game-info\/\d+(?:\/[a-z0-9-]+)?|blog(?:\/[a-z0-9-]+)?|team\/\d+)?$/
            : /^(?:(?:[a-z0-9-]+-xeberleri|gunun-xulasesi)(?:\/[a-z0-9-]+)*|hava-haqqinda|valyuta|futbol|filmler|seriallar|(?:film|serial)\/\d+|bu-gun-tarixde)?$/;
        markers.forEach(function (el) {
            el.style.display = "none";
        });
        if (!allowed.test(path)) return [];
        var limit = mobile
            ? 2
            : path === "" ||
                /^(game-info|blog|gunun-xulasesi|[a-z0-9-]+-xeberleri)/.test(
                    path,
                )
              ? 3
              : 2;
        var slots = [],
            used = new Set();
        function add(el) {
            if (!el || slots.length >= limit || used.has(el.dataset.unit))
                return;
            el.style.display = "block";
            var rect = el.getBoundingClientRect();
            if (
                rect.width < 180 ||
                (el.dataset.format === "728x90" && rect.width < 560) ||
                slots.some(function (other) {
                    return (
                        Math.abs(other.getBoundingClientRect().top - rect.top) <
                        480
                    );
                })
            ) {
                el.style.display = "none";
                return;
            }
            slots.push(el);
            used.add(el.dataset.unit);
        }
        function existing(id) {
            return markers.find(function (el) {
                return (
                    el.dataset.unit === String(id) &&
                    el.parentElement.offsetWidth &&
                    !el.closest(".fixed,dialog,form,[hidden]")
                );
            });
        }
        if (!mobile) add(existing(football ? 1 : 7));
        if (!football && path.startsWith("gunun-xulasesi/")) add(existing(8));
        if (!football && !path && !mobile) {
            add(existing(4));
            add(existing(6));
            add(existing(5));
        }
        var selector = football
            ? ".fb-game-list .ux-league,.centerContent .fbm-section,.centerContent .leagues-grid,.centerContent > div:has(> :nth-child(10)),.centerContent .prose > p,.match-info > article,.match-info .p-6.grid,.centerContent > .grid"
            : "main .bento > .data-row,main .bento > .weather-hero,main .prose > p,main article .prose > ul,main article,main #az-cities,main #int-cities,main #currency-grid,main .bg-white.shadow-lg:has(h2),main > div > .grid,main > div > .bg-white";
        function positionsForPage() {
            return Array.from(document.querySelectorAll(selector)).filter(
                function (e) {
                    return e.offsetWidth && !e.closest("a,form,dialog,table,nav,header,footer,[hidden]");
                },
            );
        }
        var positions = positionsForPage();
        var ids = football
            ? mobile
                ? [1]
                : [3, 2]
            : mobile
              ? [7, 5]
              : [4, 6, 5];
        var formats = {
            1: "300x250",
            2: "text",
            3: "728x90",
            4: "728x90",
            5: "300x250",
            6: "728x90",
            7: "text",
        };
        var footballSlots = [];
        positions.forEach(function (anchor, i) {
            var id = ids.find(function (n) {
                return (
                    !used.has(String(n)) &&
                    (formats[n] !== "728x90" ||
                        anchor.parentElement.clientWidth >= 560)
                );
            });
            if (
                !id ||
                slots.length >= limit ||
                anchor.closest("a,form,dialog,table,nav,header,footer") ||
                anchor.getBoundingClientRect().bottom + scrollY < 470 ||
                (anchor.matches(".ux-league,p") && i < (football && mobile ? 1 : 2))
            )
                return;
            var box = document.createElement("div");
            box.dataset.unit = id;
            box.dataset.format = formats[id];
            box.dataset.reklamLoaded = "true";
            box.style.cssText =
                "grid-column:1/-1;width:100%;min-width:0;clear:both;margin:18px auto;";
            anchor.after(box);
            add(box);
            if (!used.has(String(id))) box.remove();
            else if (football) footballSlots.push({ box: box, index: i });
        });
        if (footballSlots.length) {
            document.addEventListener("scores:updated", function () {
                // Reuse loaded and lazy slots when the score panel is replaced.
                var fresh = positionsForPage();
                footballSlots.forEach(function (slot) {
                    var anchor = fresh[slot.index];
                    if (anchor && !slot.box.isConnected) anchor.after(slot.box);
                });
                restrict();
            });
        }
        function restrict() {
            var cap = innerWidth < 768 ? 2 : limit;
            var visible = 0;
            slots.forEach(function (el) {
                if (!el.offsetWidth) return;
                if (
                    ++visible > cap ||
                    (el.dataset.format === "728x90" && el.offsetWidth < 560)
                )
                    el.style.display = "none";
            });
        }
        window.addEventListener("resize", restrict);
        return slots;
    }
    function init() {
        var markers = Array.from(
            document.querySelectorAll('[data-reklam],[id="reklam-ad"]'),
        );
        var candidates = portfolio ? legacySlots(markers) : markers;
        candidates.forEach(function (container) {
            if (
                (!portfolio && container.dataset.reklamLoaded) ||
                !container.dataset.unit
            )
                return;
            container.dataset.reklamLoaded = "true";
            if (!portfolio) return deliver(container);
            if (!window.IntersectionObserver) return;
            var observer = new IntersectionObserver(
                function (entries) {
                    if (
                        !entries.some(function (e) {
                            return e.isIntersecting;
                        }) ||
                        !container.offsetWidth
                    )
                        return;
                    observer.disconnect();
                    deliver(container);
                },
                { rootMargin: "250px" },
            );
            observer.observe(container);
        });
    }
    function deliver(container) {
        function fail(status) {
            container.setAttribute("data-reklam-status", status);
            if (portfolio) container.style.display = "none";
        }
        var format = container.dataset.format || "300x250";
        var sizes = {
            "300x250": "300 / 250",
            "728x90": "728 / 90",
            "320x50": "320 / 50",
        };
        if (sizes[format]) {
            container.style.aspectRatio = sizes[format];
            container.style.maxWidth = format.split("x")[0] + "px";
        }
        if (portfolio && !sizes[format]) container.style.minHeight = "130px";
        var controller = new AbortController();
        var timeout = setTimeout(function () {
            controller.abort();
        }, 8000);
        Promise.all([
            renderer(),
            fetch(
                api +
                    "/serve?unit=" +
                    encodeURIComponent(container.dataset.unit) +
                    (page ? "&page=" + page : ""),
                {
                    signal: controller.signal,
                    credentials: "omit",
                    referrerPolicy: "origin",
                },
            ).then(function (r) {
                if (!r.ok) throw Error("delivery");
                return r.json();
            }),
        ])
            .then(function (values) {
                var data = values[1];
                if (
                    !data.ad ||
                    (portfolio &&
                        (!container.offsetWidth || !container.isConnected))
                ) {
                    fail("no-fill");
                    return;
                }
                var frame;
                frame = window.ReklamRenderer.render(container, data.ad, {
                    creditBelow: portfolio,
                    label:
                        document.documentElement.lang === "az"
                            ? "Reklam"
                            : document.documentElement.lang === "ru"
                              ? "Реклама"
                              : "Advertisement",
                    onError: function () {
                        container.replaceChildren();
                        fail("image-error");
                    },
                    onReady: function () {
                        queueMicrotask(function () {
                            container.setAttribute(
                                "data-reklam-status",
                                "rendered",
                            );
                            listen(frame, data);
                            send("impression", data.token).then(function () {
                                observe(frame, data.token);
                            });
                        });
                    },
                });
            })
            .catch(function () {
                fail("unavailable");
            })
            .finally(function () {
                clearTimeout(timeout);
            });
    }
    window.ReklamAds = { init: init };
    if (document.readyState === "loading")
        document.addEventListener("DOMContentLoaded", init, { once: true });
    else init();
})();
