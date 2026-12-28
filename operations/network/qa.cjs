const { chromium } = require("../../../frontend/node_modules/playwright"),
    fs = require("fs"),
    sharp = require("../../../frontend/node_modules/sharp");
const sites = Object.keys(require("./placements.json"));
async function probe(b, target, w) {
    const url = new URL("https://" + target);
    const host = url.hostname;
    if (host === "elek.tv" && url.pathname === "/")
        url.pathname = "/az/haqqimizda";
    const legacy = ["football.biz", "bugun.az"].includes(host);
    if (!legacy && !sites.includes(host)) throw Error("Unknown host");
    const tag = target.replace(/[^a-z0-9.]+/gi, "-");
    const ctx = await b.newContext({
        viewport: { width: w, height: 850 },
        serviceWorkers: "block",
        reducedMotion: "reduce",
    });
    await ctx.route("**/*", (r) => {
        let req = r.request(),
            u = new URL(req.url());
        if (
            req.method() !== "GET" ||
            ![host, "www." + host, "api." + host].includes(u.hostname) ||
            /analytics|track|telemetry|pixel|gtag|growth(?![.](mjs|css))|beacon|collect|metrics|\/stats|\/events|\/visits|gtm[.]|facebook|doubleclick|googletag/i.test(
                u.href,
            )
        )
            return r.abort();
        return r.continue();
    });
    const units =
        JSON.parse(fs.readFileSync("units.json"))[host] ||
        (host === "football.biz"
            ? { "300x250": 1, text: 2, "728x90": 3 }
            : {
                  text: 7,
                  "728x90": 4,
                  "second:728x90": 6,
                  "300x250": 5,
                  "second:300x250": 8,
              });
    let seen = 0,
        served = 0;
    const demo = host === "vote.az" ? "sayt-az" : "vote-az";
    const mock = async (r) => {
        const u = new URL(r.request().url());
        const id = Number(u.searchParams.get("unit"));
        const format = Object.keys(units)
            .find((k) => units[k] === id)
            ?.split(":")
            .pop();
        if (!format) return r.abort();
        served++;
        return r.fulfill({
            headers: { "access-control-allow-origin": "*" },
            json: {
                unit_id: id,
                ad: {
                    format: format === "text" ? "text" : "banner_" + format,
                    title: "Ad",
                    image_url:
                        "https://api.reklam.biz/storage/ads/" +
                        demo +
                        "-" +
                        format +
                        ".webp",
                    click_url: "https://api.reklam.biz/api/track/click/1",
                },
                token: "mock",
            },
        });
    };
    await ctx.route(/\/(api|rb-public)\/serve\?unit=/, mock);
    await ctx.route(/\/(api|rb-public)\/track\//, (r) => {
        if (
            r.request().method() === "POST" &&
            r.request().url().endsWith("/impression")
        )
            seen++;
        return r.fulfill({
            headers: {
                "access-control-allow-origin": "*",
                "access-control-allow-methods": "GET,POST,OPTIONS",
                "access-control-allow-headers": "Content-Type",
            },
            json: {},
        });
    });
    await ctx.route("**/storage/ads/*.webp", (r) =>
        r.fulfill({
            path:
                "../../frontend/public/campaigns/" +
                new URL(r.request().url()).pathname.split("/").pop(),
        }),
    );
    const script = legacy
        ? null
        : "/rb-placement-" +
          JSON.parse(fs.readFileSync("hashes.json"))[host].slice(0, 12) +
          ".js";
    if (legacy || !process.env.LIVE) {
        if (!legacy)
            await ctx.route(/\/rb-placement-[a-f0-9]+[.]js/, (r) =>
                new URL(r.request().url()).pathname === script
                    ? r.fulfill({
                          path: host + ".js",
                          contentType: "application/javascript",
                      })
                    : r.abort(),
            );
        if (legacy)
            await ctx.route(
                /^https:\/\/api[.]reklam[.]biz\/(serve|ad-renderer)[.]js/,
                (r) =>
                    r.fulfill({
                        path: require("path").join(
                            __dirname,
                            "../../public",
                            new URL(r.request().url()).pathname,
                        ),
                        contentType: "application/javascript",
                    }),
            );
    }
    try {
        const p = await ctx.newPage();
        await p.goto(url.href, {
            waitUntil: "domcontentloaded",
            timeout: 30000,
        });

        p.setDefaultTimeout(7500);
        if (!process.env.LIVE && !legacy) await p.addScriptTag({ url: script });
        await p.waitForLoadState("load");
        await p.waitForTimeout(1000);
        if (host === "sayt.az") {
            await p.evaluate(() => window.scrollTo(0, 1200));
            await p.waitForTimeout(1500);
        }
        const boxes = p.locator(
            legacy ? "[data-reklam-loaded]:visible" : "[data-rb-slot]",
        );
        await boxes.first().waitFor({ state: "attached" });
        const count = await boxes.count();
        const rule = require("./rules.cjs")[host]?.find((rule) =>
            new RegExp("^/" + rule.path + "$").test(url.pathname),
        );
        const cap = legacy
            ? w < 768
                ? 2
                : 3
            : rule?.[w < 768 ? "mobile" : "max"];
        if (!cap || count > cap)
            throw Error("Unexpected placement count " + count);
        for (let i = 0; i < count; i++) {
            const box = boxes.nth(i);
            await box.scrollIntoViewIfNeeded();
            const credit = box.locator('a[href="https://reklam.biz/"]');
            await credit.waitFor();
            await p.waitForTimeout(250);
            const rect = await box.boundingBox();
            if (!rect || rect.x < -1 || rect.x + rect.width > w + 1)
                throw Error(JSON.stringify(rect));
            await sharp(await p.screenshot())
                .resize(w === 1440 ? 640 : 320)
                .jpeg()
                .toFile("test-" + tag + "-" + w + "-" + i + ".jpg");
        }
        if (served !== count || seen !== count)
            throw Error(JSON.stringify({ served, seen, count }));
        console.log("OK", target, w, count);
    } catch (e) {
        process.exitCode = 1;
        console.log(host, e.message.slice(0, 90));
    } finally {
        await ctx.close();
    }
}
(async () => {
    const b = await chromium.launch({ channel: "chrome" });
    let jobs = (
        process.argv.length > 2
            ? process.argv.slice(2)
            : [
                  ...sites,
                  "football.biz",
                  "bugun.az",
                  "yaxin.az/mekan/chinar",
                  "yaxin.az/mekan/paris",
                  "yaxin.az/mekan/coffeeco-coffee-and-chocolate",
                  "ara.az/elanlar/telefonlar",
                  "menzil.az/kiraye",
                  "toy.az/sadliq-saraylari",
                  "telefon.az/kataloq/samsung",
                  "bol.az/mehsul/iphone-16-pro",
                  "flip.az/elanlar",
                  "livescore.az/news",
                  "bugun.az/futbol",
                  "football.biz/leagues",
                  "vote.az/mukafatlar",
                  "task.az/professionals",
                  "kredit.az/xeberler",
                  "sayt.az/bloq",
                  "ureb.com/showcase",
              ]
    ).flatMap((h) => [1440, 375].map((w) => [h, w]));
    try {
        await Promise.all(
            Array.from({ length: 5 }, async () => {
                while (jobs.length) await probe(b, ...jobs.shift());
            }),
        );
    } finally {
        await b.close();
    }
})();
