// Path fragments never include query values. Only explicitly listed screens are eligible.
const sites = require("./placements.json");
const slug = "[a-z0-9-]+";
const route = (
    path,
    after,
    max = 3,
    mobile = Math.min(max, 2),
    extra = {},
) => ({ path, after, max, mobile, ...extra });
const grid = (path, selector, max = 3, mobile = 2, after = "") =>
    route(path, after, max, mobile, { grid: selector });
const story = (path, prose, max = 3, mobile = 2) =>
    route(path, prose, max, mobile, { prose });
const home = (host, max = 1, mobile = 1) =>
    route("", sites[host][1], max, mobile);
const commerce = [
    route("", "main#content section[class*=home_row__]", 3),
    grid(
        "kataloq(?:/" + slug + ")?",
        "main [class*=Listing_grid__]",
        3,
        2,
        "main [class*=blocks_faq__]",
    ),
    grid("brend/" + slug, "main [class*=Listing_grid__]", 2),
    route(
        "mehsul/" + slug,
        "main section[class*=Product_section__]:nth-of-type(3),main #reviews,main section[class*=Product_related__]",
    ),
    route(
        "muqayise(?:/" + slug + ")?",
        "main [class*=compare_tableWrap],main [class*=compare_pairs__]",
        2,
    ),
];
const rules = {
    "ara.az": [
        grid("(?:elanlar(?:/" + slug + ")*)?", "#results"),
        route("elan/" + slug, "#detail .description,#prices,#oxsar", 3, 2, {
            rail: ".offerSide",
        }),
        grid(
            "magaza(?:lar)?(?:/" + slug + ")?",
            "#results,.stores",
            2,
            2,
            "main .strip:nth-of-type(3n)",
        ),
    ],
    "menzil.az": [
        grid("(?:(?:satis|kiraye|gunluk)(?:/" + slug + ")*)?", ".feed .grid"),
        route(
            "elan/" + slug,
            ".follow .story,.follow .marketContext,.follow .grid",
        ),
        grid("magaza(?:lar)?(?:/" + slug + ")?", ".feed .grid,.stores", 2),
    ],
    "yaxin.az": [
        route("", ".citybook > :is(.rail,.brunch,.guide-tiles,.districts)"),
        route(
            "secilmisler",
            "#saved-page:has(> p.hint) .grid:has(.branch-card)",
            1,
        ),
        grid("axtar|baki/" + slug, ".results .grid"),
        route(
            "mekan/" + slug,
            ".v-main #menyu,.v-main #rey,.venue .v-more",
            3,
            2,
            { rail: ".v-visit" },
        ),
    ],
    "toy.az": [
        route(
            "",
            "main section.row,main section.row2,main section:has(> .dgrid)",
        ),
        grid(
            "elanlar|sadliq-saraylari|gelinlikler|toy-mugennileri|toy-fotoqraflari|nisan-uzukleri|gelin-makiyaji|gelin-masinlari|toy-dekoru|toy-tortlari",
            ".listing-results .grid",
            3,
            2,
            ".listing-locations",
        ),
        route(
            "(?:sadliq-sarayi|toy-fotoqrafi|toy-mugennisi|gelinlik|nisan-uzuyu|gelin-makiyaji|gelin-masini|toy-dekoru|toy-tortu)/" +
                slug,
            ".business-main > .business-section:last-of-type,#business-reviews,.business-layout + .business-section",
        ),
        grid("blog", ".blog-grid"),
        story("blog/" + slug, ".blog-content"),
    ],
    "flip.az": [
        home("flip.az", 2, 2),
        grid(
            "elanlar|az-domenler|global-domenler|hazir-biznesler|saytlar|sosial-hesablar",
            "main .grid",
            2,
            2,
            ".section-text",
        ),
        route("elanlar/" + slug, "section.description,section.similar", 2),
    ],
    "bol.az": commerce,
    "telefon.az": commerce.map((rule) => ({ ...rule })),
    "vote.az": [
        route(
            "(?:mukafatlar(?:/sehife/[0-9]+)?|sorgular|dueller)?",
            ".frontPage .frontAwards,.frontPage .frontDuels,.shelf:has(.stories a),.shelf:has(.pollDirectory),main .publicGrid,main #more:has(a)",
            2,
            1,
        ),
        route(
            "(?:mukafatlar|dueller|sorgular)/" + slug,
            "main:has(#ballot.chart .standings) #extras:not([hidden]),main #more.related,main #more.otherDuels,main #more:has(a)",
            1,
        ),
    ],
    "sayt.az": [
        home("sayt.az"),
        grid("bloq", ".site-blog-rows", 2, 1, ".site-blog-rows"),
        story("bloq/" + slug, ".site-prose", 2, 1),
        route("portfolio", "main section[class*=portfolio_category__]", 2, 1),
        route(
            "web-hosting|domain",
            "#hosting-comparison,#hosting-questions,#domain-questions,#home-articles",
            2,
            1,
        ),
    ],
    "ureb.com": [
        route("", "#features,#showcase", 2, 1),
        route("showcase|about", "#top10,#catalog,#story,#values", 2, 1),
        grid(
            "templates|blog",
            "main :is(#templates,section) .grid",
            2,
            1,
            "#templates,main section.py-16",
        ),
        story("blog/" + slug, "main .prose", 2, 1),
    ],
    "livescore.az": [
        route(
            "(?:today|yesterday|tomorrow|livescore|finished|not-started)?",
            ".az-score-page .ux-league,.az-index-feature,.az-index-table-section",
            3,
            2,
            { skip: 1, scores: true },
        ),
        route("match/[0-9]+(?:/" + slug + ")?", "main .azm-section"),
        route(
            "(?:league|team)/[0-9]+(?:/" + slug + ")?|leagues|news",
            ".az-standings,.az-index-feature,.az-index-table-section,.az-index-posts",
            2,
        ),
        story("news/" + slug, "main article", 3, 2),
    ],
    "task.az": [
        route(
            "",
            "main > div > section:nth-of-type(2),main > div > section:nth-of-type(4)",
            2,
            1,
        ),
        grid("professionals|tasks", "main .grid.grid-cols-1.gap-6.mb-8", 2, 1),
        route(
            "professionals/" + slug,
            "main #portfolio,main section:has(.grid)",
            2,
            1,
        ),
        route("faq|about", "main section.py-16", 2, 1),
    ],
    "kredit.az": [
        home("kredit.az"),
        grid(
            "xeberler|rehberler",
            "main .grid.grid-cols-1.gap-4,main .space-y-4:has(a[href*='/guides/'])",
            2,
            1,
            "main .prose,main .space-y-4:has(a[href*='/guides/'])",
        ),
        story("(?:xeberler|rehberler|guides)/" + slug, "main .prose", 2, 1),
    ],
    "elek.tv": [route("az/haqqimizda", sites["elek.tv"][1], 1)],
    "derman.az": [home("derman.az")],
    "satis.az": [home("satis.az")],
    "reklam.biz": [home("reklam.biz")],
};
for (const [host, list] of Object.entries(rules)) {
    for (const rule of list) {
        const language = host === "elek.tv" ? "" : "(?:(?:az|en|ru)/)?";
        rule.path = !rule.path
            ? "(?:(?:az|en|ru)/?)?"
            : language + "(?:" + rule.path + ")" + (rule.path ? "/?" : "");
    }
}
module.exports = rules;
