const fs = require("fs"),
    crypto = require("crypto"),
    hashes = JSON.parse(fs.readFileSync("hashes.json"));
(async () => {
    for (const host of Object.keys(hashes)) {
        const r = await fetch(
            "https://" +
                host +
                "/rb-placement-" +
                hashes[host].slice(0, 12) +
                ".js",
            { redirect: "error", signal: AbortSignal.timeout(10000) },
        ).catch(() => null);
        console.log(
            host,
            r?.status,
            !!r &&
                crypto
                    .createHash("sha256")
                    .update(Buffer.from(await r.arrayBuffer()))
                    .digest("hex") === hashes[host],
        );
    }
})();
