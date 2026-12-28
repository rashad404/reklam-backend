const fs = require("node:fs"),
    path = require("node:path"),
    crypto = require("node:crypto");
const sites = require("./placements.json");
const { minify_sync } = require(
    require.resolve("next/dist/compiled/terser", {
        paths: [path.resolve(__dirname, "../../../frontend")],
    }),
);
const dest = path.resolve(process.argv[2]);
const rules = require("./rules.cjs");
const inventory = {};
for (const host of Object.keys(sites)) {
    const keys = ["728x90", "320x50"];
    for (let i = 2; i <= Math.max(...rules[host].map((r) => r.max)); i++)
        keys.push(i + ":728x90", i + ":320x50");
    if (rules[host].some((r) => r.rail)) keys.push("rail:300x250");
    inventory[host] = keys;
}
if (process.argv[3] === "--inventory") {
    fs.writeFileSync(
        path.join(dest, "inventory.json"),
        JSON.stringify(inventory, null, 2),
    );
    process.exit(0);
}
const units = JSON.parse(fs.readFileSync(path.join(dest, "units.json")));
const write = (name, text) => fs.writeFileSync(path.join(dest, name), text);
const raw = fs.readFileSync(path.join(__dirname, "slot.js"), "utf8");
const map = [],
    dirs = [],
    hashes = {};
for (const [host, [dir]] of Object.entries(sites)) {
    const local = [
        "vote.az",
        "yaxin.az",
        "ara.az",
        "menzil.az",
        "toy.az",
    ].includes(host);
    const values = units[host],
        ids = inventory[host].map((key) => values[key]);
    if (
        ids.some((id) => !Number.isSafeInteger(id) || id <= 0) ||
        new Set(ids).size !== ids.length
    )
        throw Error(host);
    const config = { host, rules: rules[host], units: values, local };
    const code = minify_sync(raw.replace("CONFIG", JSON.stringify(config)), {
        compress: true,
        mangle: true,
    }).code;
    hashes[host] = crypto.createHash("sha256").update(code).digest("hex");
    write(host + ".js", code);
    const domain = host.replace(".", "[.]");
    const restrict =
        'if ($host !~* "^(www[.])?' + domain + '$") { return 404; }';
    const page = rules[host].map((r) => r.path).join("|");
    map.push(
        ' "~^(?:www[.])?' +
            domain +
            ":/(?:" +
            page +
            ')(?:[?].*)?$" "</head>";',
    );
    let conf = `location = /rb-placement-${hashes[host].slice(0, 12)}.js {
   ${restrict}
   alias /usr/local/share/reklam-network/v1/${host}.js;
   default_type application/javascript;
   expires 5m;
}
`;
    if (local) {
        for (const route of [
            "serve",
            "track/impression",
            "track/viewable",
            "track/activation",
        ]) {
            conf += `location = /rb-public/${route} {
   ${restrict}
   ${
       route === "serve"
           ? `if ($request_method != GET) { return 405; }
   if ($args !~ "^unit=(${ids.join("|")})(?:&page=[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12})?$") { return 404; }`
           : `if ($request_method != POST) { return 405; }
   if ($args != "") { return 404; }`
   }
   client_max_body_size 4k;
   proxy_pass_request_headers off;
   proxy_set_header Host api.reklam.biz;
   proxy_set_header X-Forwarded-For $remote_addr;
   proxy_set_header X-Forwarded-Proto https;
   proxy_set_header User-Agent $http_user_agent;
   proxy_set_header Referer https://$host/;
   ${route === "track/activation" ? "proxy_set_header Origin $http_origin;" : ""}
   proxy_set_header Accept application/json;
   proxy_set_header Content-Type ${route === "track/activation" ? "application/x-www-form-urlencoded" : "application/json"};
   proxy_hide_header Set-Cookie;
   proxy_cache off;
   proxy_ssl_server_name on;
   proxy_ssl_name api.reklam.biz;
   proxy_read_timeout 8s;
   proxy_pass https://127.0.0.1/api/${route};
}
`;
        }
        conf += `location ^~ /rb-public/storage/ {
   ${restrict}
   if ($uri !~ "^/rb-public/storage/(ads|banners)/[a-zA-Z0-9_-]+[.](webp|png|jpe?g)$") { return 404; }
   proxy_pass_request_headers off;
   proxy_set_header Host api.reklam.biz;
   proxy_ssl_server_name on;
   proxy_ssl_name api.reklam.biz;
   proxy_hide_header Set-Cookie;
   limit_except GET { deny all; }
   proxy_pass https://127.0.0.1/storage/;
}
`;
    }
    write(host + ".conf", conf);
    write(
        host + ".on",
        conf +
            `sub_filter $reklam_end_head '<script async src="/rb-placement-${hashes[host].slice(0, 12)}.js"></script></head>';
`,
    );
    dirs.push(host + " " + dir);
}
write(
    "00-reklam-network.conf",
    'map "$host:$request_uri" $reklam_end_head {\n default "";\n' +
        map.join("\n") +
        "\n}\n",
);
write("hosts", dirs.join("\n") + "\n");
write("hashes.json", JSON.stringify(hashes));
const registered = Object.keys(sites).flatMap((host) =>
    inventory[host].map((k) => units[host][k]),
);
if (new Set(registered).size !== registered.length)
    throw Error("Overlapping network units");
write("network-unit-ids.txt", registered.join(",") + "\n");
