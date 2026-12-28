// Run with node --test tests/browser/traffic.cjs alongside the frontend checkout.
const { test } = require("node:test");
const assert = require("node:assert/strict");
const path = require("node:path");
const { chromium } = require(
    require.resolve("playwright", {
        paths: [path.resolve(__dirname, "../../../frontend")],
    }),
);

for (const input of ["mouse", "keyboard", "touch", "middle"]) {
    test("Native activation with delayed tracking: " + input, async () => {
        const browser = await chromium.launch({ channel: "chrome" });
        try {
            const mobile = input === "touch";
            const ctx = await browser.newContext({
                hasTouch: mobile,
                viewport: { width: mobile ? 375 : 1440, height: 850 },
            });
            const requests = [];
            const signals = [];
            let release;
            const stalled = new Promise((resolve) => {
                release = resolve;
            });
            await ctx.route("**/*", async (route) => {
                const req = route.request(),
                    u = new URL(req.url());
                if (u.host === "site.test")
                    return route.fulfill({
                        contentType: "text/html",
                        body: '<div data-reklam data-unit="1"></div><script src="https://ads.test/serve.js"></script>',
                    });
                if (u.host !== "ads.test") return route.abort();
                const headers = {
                    "access-control-allow-origin": "*",
                    "access-control-allow-headers": "content-type",
                };
                requests.push(u.pathname);
                if (req.method() === "OPTIONS")
                    return route.fulfill({ headers, status: 204 });
                if (["/serve.js", "/ad-renderer.js"].includes(u.pathname))
                    return route.fulfill({
                        path: path.join(__dirname, "../../public", u.pathname),
                    });
                if (u.pathname === "/api/serve") {
                    assert.ok(u.searchParams.get("page"));
                    return route.fulfill({
                        headers,
                        json: {
                            token: "delivery",
                            proof: "one-use",
                            ad: {
                                format: "text",
                                title: "Test",
                                click_url: "https://ads.test/go",
                            },
                        },
                    });
                }
                if (u.pathname === "/api/track/activation") {
                    signals.push(req.postData());
                    await stalled;
                    return route.abort();
                }
                if (u.pathname === "/go")
                    return route.fulfill({
                        contentType: "text/html",
                        body: "destination",
                    });
                return route.fulfill({ headers, json: {} });
            });
            const page = await ctx.newPage();
            page.setDefaultTimeout(5000);
            await page.goto("https://site.test/");
            const link = page
                .locator('[data-reklam-status="rendered"] a')
                .first();
            await link.waitFor();
            assert.equal(requests.filter((x) => x === "/api/serve").length, 1);
            assert.equal(signals.length, 0);
            await link.evaluate((el) => {
                el.addEventListener("click", (e) => e.preventDefault(), {
                    once: true,
                });
                el.click();
            });
            if (input === "middle") {
                // Tab creation on middle click is platform-dependent. Verify the
                // browser receives a trusted event with its default action intact.
                await link.evaluate((el) =>
                    el.addEventListener("auxclick", (e) => {
                        el.dataset.native = String(
                            e.isTrusted && !e.defaultPrevented,
                        );
                    }),
                );
                const posted = ctx.waitForEvent("request", {
                    predicate: (r) => r.url().endsWith("/activation"),
                    timeout: 5000,
                });
                await link.click({ button: "middle" });
                const request = await posted;
                assert.equal(
                    request.postData(),
                    "token=delivery&proof=one-use",
                );
                assert.equal(await link.getAttribute("data-native"), "true");
                release();
                return;
            }
            const next = ctx.waitForEvent("page", { timeout: 5000 });
            if (input === "touch") await link.tap();
            else if (input === "keyboard") await link.press("Enter");
            else await link.click();
            const opened = await next;
            await opened.waitForURL("https://ads.test/go", {
                timeout: 5000,
            });
            assert.equal(
                await opened.locator("body").innerText(),
                "destination",
            );
            assert.deepEqual(signals, ["token=delivery&proof=one-use"]);
            release();
        } finally {
            await browser.close();
        }
    });
}
