# Reklam.biz traffic quality

Goal: readers see the same ads and reach the advertiser immediately. No CAPTCHA, extra page, third-party lookup, synchronous scoring or tracking dependency on navigation. Protect advertisers and honest publishers. Keep existing CPM semantics separate.

1. [x] Tie each CPC delivery, render and redirect to a short-lived page visit. Keep ad and placement identity server-controlled. Do not fingerprint visitors.
2. [x] Collect native activation and existing 50% / one second visibility evidence in the background. Support touch, keyboard, assistive technology and middle clicks. A missing signal alone is inconclusive.
3. [x] Score after a grace period for delayed signals. Recognize repeated multi-placement bursts even across IPs. Separate invalid, suspicious, pending and valid events. Do not treat IP changes, shared networks or quick clicks alone as fraud.
4. [ ] Protect settlement. In enforcement only validated unique clicks can debit an advertiser and credit a publisher once. Preserve price, budget, daily limit, eligibility and reconciliation. Plan pending budget reservations, audited credits and reversals as a separate ledger step.
5. [ ] Admin review by site, placement, time and reason, with anomaly summaries and dispute history. Restrict access.
6. [ ] Show publishers and advertisers raw, filtered, pending and paid traffic separately in their own reports, with localized explanations. No visitor identifiers or detailed rules.
7. [ ] Compare shadow decisions against normal billing before enabling enforcement. Check worker lag, false positives, network failures, privacy retention, cost and latency. Rehearse on disposable data first. Monitor production, tune, then enforce. Never re-bill shadow data.

Evidence: Football.biz showed coordinated bursts. IP mismatches do not prove fraud. All four recently billed clicks did have render records. A valid delivery token and an impression alone cannot establish a human action.

Release checks: test retries and out-of-order events, coordinated clicks, accessibility, delayed signals, inactive campaigns, stale bids, Baku midnight, duplicate processing, balance reconciliation and blocked telemetry. Compare embed size and request waterfalls. No retroactive deductions or changes to historic balances.

## Local work completed on 2026-12-28

- [x] Phase 4 initial gate. Laravel defers tracking until after the redirect. A failed tracking write can lose an event, but cannot turn the destination into an error page. The scheduler runs traffic:review every minute on up to 1,000 pending rows at least 90 seconds old. One transaction per review. An enforcement click needs a matching render, separate browser activation and compatible user agent. Three or more deliveries clicked within a minute of a click on the same page are flagged. Delivery ID binds evidence. Trust signals are heuristic and can be simulated. They cannot certify a human. No cross-site cookie or persistent browser ID. Daily retention clears page IDs older than one day.
- [x] Phase 5 initial operator report. Run php artisan traffic:quality --day=2026-12-28 from backend for site, placement, decision, reason, actual charge count and cost in Baku time. Use a different date as needed.
- [x] Local migration 2026_12_28_000004_click_quality applied to local MySQL. Zero unexplained balances before and after. 46 backend cases passed. Existing PortfolioTest fails on the unrelated banner file size limit. Four browser cases passed with network isolated and activation reporting stalled. Mouse, touch and keyboard reached the destination. Middle click emitted the signal and preserved the native default event. Platform tab behavior varies. Compressed serve.js increased from 1316 to 1542 bytes with gzip. No new ad-load request. No production performance measurements.

## Rollout and outstanding work

Use CLICK_QUALITY_MODE=shadow for observation. This deliberately preserves current billing. With enforce only valid, unique and still eligible CPC events can be charged. Each row retains its initial mode. Missing activation, changed browser, or a burst suppresses automatic charging in enforcement. Unresolved events are not automatically released for payment. A bid change, budget exhaustion, crossing Baku midnight or more than 15 minutes of delay can leave a valid review unbilled. Current checks avoid overspending but do not reserve funds. Implement reservations, late adjustments and audited reversals before broader rollout. Leave CPM untouched.

Before activating enforcement, verify the scheduler, watch pending counts, check real server response flushing, verify actual embed versions across publishers and measure decisions in shadow mode. Cached copies of serve.js cannot send activation. Compare against independently verified human visits including keyboard, embedded browsers and blocked telemetry. The burst signal groups one page only. Additional repeat pattern analysis, admin review UI, owner-facing summaries, real traffic calibration and rollout are outstanding. No deployment or retroactive billing changes in this step.
