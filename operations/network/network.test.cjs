const test = require("node:test"),
    assert = require("node:assert/strict");
const fs = require("node:fs"),
    path = require("node:path"),
    os = require("node:os");
const { execFileSync } = require("node:child_process");
const { JSDOM } = require("jsdom");
const rules = require("./rules.cjs"),
    inventory = require("./inventory.json");
const root = fs.mkdtempSync(path.join(os.tmpdir(), "rb-"));
let id = 10;
const units = Object.fromEntries(
    Object.entries(inventory).map(([host, keys]) => [
        host,
        Object.fromEntries(keys.map((k) => [k, id++])),
    ]),
);
fs.writeFileSync(path.join(root, "units.json"), JSON.stringify(units));
execFileSync(process.execPath, [path.join(__dirname, "generate.cjs"), root]);
test.after(() => fs.rmSync(root, { recursive: true, force: true }));
const script = (file) => fs.readFileSync(file, "utf8");
const api = "https://api.reklam.biz";
function fixture(url, html, width = 1440, fill = true) {
    const dom = new JSDOM(html, {
        url,
        runScripts: "outside-only",
        pretendToBeVisual: true,
    });
    const w = dom.window,
        d = w.document,
        host = w.location.hostname;
    w.innerWidth = width;
    const calls = [],
        observed = new Set();
    w.IntersectionObserver = class {
        constructor(cb, opts) {
            this.cb = cb;
            this.lazy = opts.rootMargin;
        }
        observe(el) {
            this.el = el;
            if (this.lazy) observed.add(this);
        }
        disconnect() {
            observed.delete(this);
        }
    };
    w.requestAnimationFrame = (cb) =>
        queueMicrotask(() => {
            if (w.document) cb();
        });
    w.HTMLElement.prototype.getBoundingClientRect = function () {
        const prev = this.previousElementSibling;
        const top =
            this.hasAttribute("data-rb-slot") || this.dataset.reklamLoaded
                ? Number((prev || this.parentElement)?.dataset.y || 0) + 200
                : Number(this.dataset.y || 0);
        return { width: this.offsetWidth, top, bottom: top + 200, height: 200 };
    };
    for (const prop of ["offsetWidth", "clientWidth"])
        Object.defineProperty(w.HTMLElement.prototype, prop, {
            get() {
                return this.closest('[hidden],[style*="display: none"]')
                    ? 0
                    : Math.min(
                          width - 28,
                          Number.parseInt(this.style.maxWidth) || 900,
                      );
            },
        });
    w.HTMLImageElement.prototype.decode = async function () {
        const [width, height] = this.src
            .match(/(\d+)x(\d+)/)
            .slice(1)
            .map(Number);
        Object.defineProperties(this, {
            naturalWidth: { value: width },
            naturalHeight: { value: height },
        });
    };
    w.fetch = async (url, options) => {
        const u = new URL(url, w.location.href);
        calls.push(u);
        const unit = Number(u.searchParams.get("unit")),
            format = Object.keys(units[host] || {})
                .find((k) => units[host][k] === unit)
                ?.split(":")
                .pop() || (host === "football.biz" && unit === 1 ? "300x250" : undefined);
        return {
            ok: true,
            json: async () =>
                fill
                    ? {
                          token: "mock",
                          unit_id: unit,
                          ad: {
                              title: "Maşınını satırsan?",
                              format: "banner_" + format,
                              image_url:
                                  api + "/storage/ads/" +
                                  (host === "livescore.az" ? "rb26-ara-az-" : "") + format + ".webp",
                              click_url: api + "/api/track/click/1",
                          },
                      }
                    : { ad: null },
        };
    };
    if (units[host]) w.eval(script(path.join(root, host + ".js")));
    else {
        Object.defineProperty(d, "currentScript", {
            value: { src: api + "/serve.js" },
        });
        w.eval(script(path.join(__dirname, "../../public/ad-renderer.js")));
        w.eval(script(path.join(__dirname, "../../public/serve.js")));
    }
    const tick = () => new Promise((r) => setImmediate(r));
    return {
        d,
        w,
        calls,
        tick,
        boxes: () => [...d.querySelectorAll("[data-rb-slot]")],
        load: async () => {
            await tick();
            for (const o of observed) o.cb([{ isIntersecting: true }]);
            await tick();
        },
        close: () => w.close(),
    };
}
const cards = (n) =>
    '<div id="results">' +
    Array.from(
        { length: n },
        (_, i) =>
            '<article data-y="' +
            (300 + Math.floor(i / 4) * 300) +
            '"></article>',
    ).join("") +
    "</div>";
test("production bundles and Nginx map agree on inner routes and exclusions", () => {
    const lines = script(path.join(root, "00-reklam-network.conf"))
        .split("\n")
        .filter((l) => l.includes("</head>"))
        .map((l) => new RegExp(l.split('"')[1].slice(1)));
    assert.equal(lines.length, 17);
    for (const [host, list] of Object.entries(rules)) {
        for (const route of [
            "/",
            "/ru/",
            "/auth/login",
            "/checkout",
            "/account",
            "/messages",
            "/admin",
            "/elanlar/telefonlar?page=2",
            "/mekan/chinar",
            "/az/haqqimizda",
            "/mehsul/model",
            "/game-info/3",
            "/today?filter=all",
            "/ru/tomorrow",
            "/not-started",
        ]) {
            const match = lines.some((re) => re.test(host + ":" + route));
            assert.equal(
                match,
                list.some((r) =>
                    new RegExp("^/" + r.path + "$").test(route.split("?")[0]),
                ),
                host + route,
            );
            if (/^\/(auth|checkout|account|messages|admin)/.test(route))
                assert.equal(match, false);
        }
    }
    const proxy = script(path.join(root, "ara.az.on"));
    assert.match(proxy, /track\/activation/);
    assert.match(proxy, /&page=/);
    assert.ok(proxy.includes("proxy_set_header Origin $http_origin;"));
});
for (const width of [320, 375, 390, 440, 600, 768, 900, 1440])
    test(
        "whole rows, caps, shared page and one impression per creative at " +
            width,
        async (t) => {
            const f = fixture(
                "https://ara.az/elanlar/telefonlar?q=private",
                cards(44),
                width,
            );
            t.after(f.close);
            await f.tick();
            assert.equal(f.calls.length, 0);
            await f.load();
            await f.load();
            const cap = width < 768 ? 2 : 3;
            assert.equal(f.boxes().length, cap);
            for (const box of f.boxes()) {
                assert.equal(box.clientWidth, Math.min(width - 28, width < 768 ? 480 : 970));
                assert.equal(box.shadowRoot.querySelector("div"), null);
                assert.equal(box.shadowRoot.querySelector("a").textContent, "");
                assert.equal(box.shadowRoot.querySelector("img").naturalWidth, width < 768 ? 320 : 728);
                assert.equal(
                    box.previousElementSibling.dataset.y !==
                        box.nextElementSibling.dataset.y,
                    true,
                );
                assert.equal(
                    box.shadowRoot.querySelector("small a").href,
                    "https://reklam.biz/",
                );
                assert.match(
                    box.shadowRoot.querySelector("a").href,
                    /track\/click/,
                );
            }
            const serves = f.calls.filter((u) => u.pathname.endsWith("serve"));
            assert.equal(serves.length, cap);
            assert.equal(
                new Set(serves.map((u) => u.searchParams.get("page"))).size,
                1,
            );
            assert.ok(
                serves.every(
                    (u) =>
                        u.searchParams.has("page") &&
                        !u.href.includes("private"),
                ),
            );
            assert.equal(
                f.calls.filter((u) => u.pathname.endsWith("impression")).length,
                cap,
            );
            f.w.history.pushState({}, "", "/checkout");
            await f.tick();
            assert.equal(f.boxes().length, 0);
        },
    );
test("no fill collapses without a retry loop", async (t) => {
    const f = fixture("https://ara.az/", cards(44), 1440, false);
    t.after(f.close);
    await f.load();
    await f.load();
    assert.equal(f.boxes().length, 0);
    assert.equal(f.calls.length, 3);
});
test("venue sidebar, menu and reviews with map exit", async (t) => {
    const f = fixture(
        "https://yaxin.az/mekan/chinar",
        '<aside class="v-visit" data-y="350"></aside><div class="v-main"><section id="menyu" data-y="1300"></section><section id="rey" data-y="2200"></section></div>',
    );
    t.after(f.close);
    await f.load();
    assert.equal(f.boxes().length, 3);
    assert.equal(f.d.querySelector(".v-visit aside").clientWidth, 300);
    assert.ok(f.d.querySelector("#menyu + aside"));
    f.w.history.pushState({}, "", "/axtar?map=1");
    await f.tick();
    assert.equal(f.boxes().length, 0);
});
test("legacy duplicate drawers never deliver twice", async (t) => {
    const f = fixture(
        "https://football.biz/game-info/10/test",
        '<div hidden><div data-reklam data-unit="2"></div></div><div data-reklam data-unit="1" data-format="300x250"></div><div class="centerContent"><section class="fbm-section" data-y="900"></section><section class="fbm-section" data-y="1900"></section></div>',
        1440,
        false,
    );
    t.after(f.close);
    await f.load();
    f.w.ReklamAds.init();
    await f.load();
    assert.deepEqual(
        f.calls.map((u) => u.searchParams.get("unit")),
        ["1", "3", "2"],
    );
});
// Optional offline smoke run. Normalized fixtures supply synthetic element positions.
// This checks selectors, not CSS or visibility in a rendered browser.
if (process.env.RB_FIXTURES)
    test("audited markup stays inside caps", async () => {
        const dir = process.env.RB_FIXTURES,
            urls = JSON.parse(script(path.join(dir, "urls.json")));
        let missing = [],
            eligible = 0;
        for (const [i, url] of urls.entries()) {
            const { hostname, pathname } = new URL(url);
            const rule = rules[hostname]?.find((r) =>
                new RegExp("^/" + r.path + "$").test(pathname),
            );
            for (const width of [1440, 375]) {
                const f = fixture(
                    url,
                    script(path.join(dir, i + ".tmp")),
                    width,
                    false,
                );
                await f.load();
                const n = f.calls.length;
                f.close();
                if (rules[hostname] && !rule) assert.equal(n, 0, url);
                else {
                    eligible++;
                    if (!n) missing.push(i);
                    assert.ok(
                        n <=
                            (width === 375
                                ? rule?.mobile || 2
                                : rule?.max || 3),
                        url,
                    );
                }
            }
        }
        console.log({ eligible, missing });
    });
test("blocked pages, maps, empty guest lists and private saved pages never request ads", async () => {
    for (const [url, markup] of [
        ["ara.az/checkout", cards(48)],
        ["ara.az/elanlar?map=1", cards(48)],
        [
            "elek.tv/az/cizgi-filmleri",
            '<article class="landing-page"><div class="landing-section" data-y="800"></div></article>',
        ],
        [
            "derman.az/mehsul/medicine",
            '<main id="content"><section class="home_facts__test" data-y="800"></section></main>',
        ],
        [
            "vote.az/dueller/a",
            '<main><section id="ballot" data-y="800"></section></main>',
        ],
        ["bugun.az/voting", '<div data-reklam data-unit="7"></div>'],
        [
            "yaxin.az/secilmisler",
            '<section id="saved-page"><div class="grid" data-y="900"><article class="branch-card"></article></div></section>',
        ],
    ]) {
        const f = fixture("https://" + url, markup);
        await f.load();
        assert.equal(f.calls.length, 0, url);
        f.close();
    }
});
test("sparse venue waits for nearby cards and never uses an empty review panel", async (t) => {
    const f = fixture(
        "https://yaxin.az/mekan/paris",
        '<section class="venue"><aside class="v-visit" data-y="500"></aside><div class="v-main"><div id="rey" data-y="1400"></div></div><section class="v-more" data-y="2300"></section></section>',
    );
    t.after(f.close);
    await f.load();
    assert.equal(f.boxes().length, 1);
    assert.ok(f.d.querySelector(".v-more + aside"));
});
test("Bugun mobile inserts in content and suppresses the desktop rail", async (t) => {
    const f = fixture(
        "https://bugun.az/futbol",
        '<div data-reklam data-unit="7"></div><main>' +
            [800, 1600, 2600]
                .map(
                    (y) =>
                        '<div class="bg-white shadow-lg" data-y="' +
                        y +
                        '"><h2>League</h2></div>',
                )
                .join("") +
            "</main>",
        375,
        false,
    );
    t.after(f.close);
    await f.load();
    assert.deepEqual(
        f.calls.map((u) => u.searchParams.get("unit")),
        ["7", "5"],
    );
});
test("late public content mounts once, including delayed Vote and Next screens", async () => {
    const grid =
        '<div class="grid grid-cols-1 gap-4 gap-6 mb-8">' +
        cards(20).replace('<div id="results">', "");
    for (const [url, markup] of [
        [
            "vote.az/",
            '<div class="frontPage"><section class="frontAwards" data-y="600"></section></div>',
        ],
        [
            "vote.az/mukafatlar",
            '<section class="shelf" data-y="600"><div class="stories"><a></a></div></section>',
        ],
        [
            "vote.az/dueller/test",
            '<main><div class="otherDuels" id="more" data-y="600"></div></main>',
        ],
        ["sayt.az/", '<div id="home-articles" data-y="800"></div>'],
        [
            "derman.az/",
            '<main id="content"><section class="home_facts__sample" data-y="800"></section></main>',
        ],
        [
            "elek.tv/az/haqqimizda",
            '<article class="landing-page"><section class="landing-section" data-y="800"></section></article>',
        ],
        ["task.az/professionals", "<main>" + grid + "</main>"],
        ["kredit.az/xeberler", "<main>" + grid + "</main>"],
        [
            "kredit.az/rehberler",
            '<main><div class="space-y-4" data-y="750"><a href="/az/guides/one"></a></div></main>',
        ],
    ]) {
        const f = fixture("https://" + url, "<body></body>", 375);
        await f.load();
        assert.equal(f.calls.length, 0);
        f.d.body.innerHTML = markup;
        await f.load();
        assert.equal(f.boxes().length, 1, url);
        f.w.history.replaceState({}, "", "?utm_source=test");
        await f.load();
        assert.equal(
            f.calls.filter((u) => u.pathname.endsWith("serve")).length,
            1,
            url,
        );
        f.close();
    }
});
const scores = Array.from({ length: 6 }, (_, i) =>
    '<section class="ux-league" data-y="' + (400 + 850 * i) + '"></section>',
).join("");
test("Football mobile reuses its image unit across score panel refreshes", async (t) => {
    const f = fixture("https://football.biz/",
        '<div data-reklam data-unit="2"></div><div class="fb-game-list">' + scores + '</div>', 440);
    t.after(f.close);
    f.d.documentElement.lang = "az";
    await f.load();
    const slot = f.d.querySelector("[data-reklam-loaded]");
    assert.equal(slot.dataset.unit, "1");
    assert.ok(slot.querySelector("img"));
    assert.equal(slot.lastElementChild.textContent, "Reklam.biz");
    for (let i = 0; i < 3; i++) {
        f.d.querySelector(".fb-game-list").innerHTML = scores;
        f.d.dispatchEvent(new f.w.Event("scores:updated"));
        await f.load();
        assert.equal(f.d.querySelector("[data-reklam-loaded]"), slot);
    }
    assert.equal(f.calls.filter(u => u.pathname.endsWith("/serve")).length, 1);
});
for (const [lang, credit] of [["az","Reklam.biz"], ["ru","Реклама от Reklam.biz"], ["en","Ad by Reklam.biz"]]) {
    test("Livescore mobile survives /today and league replacement in " + lang, async (t) => {
        const f = fixture("https://livescore.az/",
            '<main class="az-score-page"><div hidden>' + scores + '</div></main>', 375);
        t.after(f.close);
        f.d.documentElement.lang = lang;
        await f.tick();
        const board = f.d.querySelector("main div");
        board.hidden = false;
        f.w.history.replaceState(null, "", "/today?filter=all");
        await f.load();
        const first = f.boxes();
        assert.equal(first.length, 2);
        const banner = first[0].shadowRoot.querySelector("a");
        assert.equal(banner.textContent, "");
        assert.equal(banner.children.length, 1);
        assert.match(banner.querySelector("img.mobile").src, /rb100-ara-az-340x100.webp$/);
        assert.equal(first[0].shadowRoot.querySelector("small a").textContent, credit);
        board.innerHTML = scores;
        await f.load();
        assert.equal(f.boxes()[0], first[0]);
        assert.equal(f.boxes()[1], first[1]);
        assert.equal(f.calls.filter(u => u.pathname.endsWith("/serve")).length, 2);
    });
}
