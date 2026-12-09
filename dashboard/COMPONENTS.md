# Thunder Bot Dashboard — Component References

Every UI pattern below was **researched on 21st.dev and remixed by hand** in Tailwind CSS.
No component code was copied verbatim; each entry notes the source and what was adapted
for this light-theme, navy-accent, no-slop SaaS dashboard.

| # | Our component | 21st.dev reference | What we adapted |
|---|---|---|---|
| 1 | `AppShell` sidebar | https://21st.dev/community/components/aceternity/sidebar/default | Hover-expand sidebar with nav-link rows + lucide icons and active states → rebuilt as a fixed-width desktop sidebar (no framer-motion): active link gets a navy left indicator bar + `bg-brand-50` wash, brand lockup on top, user card with role menu + logout at the bottom. Mobile becomes a left slide-in drawer instead of hover-expand. |
| 2 | `StatCard` | StatCard API from cxportal design system (`title/value/trend/trendType/icon`) + the Once UI "KPI stat cards" recipe (label row with icon, big number, delta line — *not* wrapped in a generic Card) | Hand-rolled tile: icon chip in navy-50, 3xl value, optional delta line with trending up/down icon in emerald/red. Optional `href` makes the whole tile a link. |
| 3 | `DataTable` | shadcn `Table` pattern / 21st.dev tables category (sortable, hoverable tables with status badges and row actions) | Generic typed table: uppercase micro-headers, `hover:bg` rows, skeleton rows while loading, built-in `EmptyState` slot, column `render` functions, optional row-click navigation with `stopPropagation` on action buttons. |
| 4 | `Sheet` (create/edit forms) | shadcn `Sheet` — slide-in panel for admin work (mobile: full-screen) | Right slide-over with dimmed overlay, `sheet-in` CSS keyframe, Escape + backdrop close, body scroll-lock while open, header/body/footer slots. Same treatment reused for the mobile nav drawer (mirrored with `sheet-in-left`). |
| 5 | `Badge` + `statusTone` | 21st.dev badges category (status indicators, tier labels) | Pill with inset ring + optional dot; `statusTone()` maps free-form API status strings (active/pending/failed/…) to semantic tones so any backend wording renders sensibly. |
| 6 | `Modal` / `ConfirmDelete` | shadcn `Dialog` pattern (modal windows for forms and confirmations) | Centered dialog with `pop-in` keyframe, Escape/backdrop close, and a pre-wired destructive confirm variant with a red "cannot be undone" notice. |
| 7 | `Tabs` | 21st.dev tabs category (animated underline tabs) | Simple underline tab bar: navy `border-b-2` active indicator, optional count badges, `role="tablist"` semantics. No animation library. |
| 8 | Login page | 21st.dev auth-flow composition: centered `min-h-screen` container → sign-in card | Minimal centered card with brand lockup, email + password fields, inline red error box, and role-based redirect after sign-in (admin → `/admin`, client → `/client`). |
| 9 | Landing hero | 21st.dev hero design principles: max ~80vh, one bold headline (≤2 lines), subtext (≤20 words), one primary + one ghost CTA, a stat strip | Two-column light hero: eyebrow pill "By Thunder Nexus", headline + dual CTAs, and a **live chat mock** (Bengali/English Messenger exchange ending in a COD order) as the product visual instead of a screenshot. Background is a subtle dot-grid texture — no gradient orbs. |
| 10 | Feature grid | https://21st.dev/community/components/efferd/grid-card/default | Icon cards with hover lift (`-translate-y-1` + stronger shadow), each with icon chip, title, one-line description. Recolored to navy/slate, no gradients. |
| 11 | Pricing teaser | 21st.dev pricing-table anatomy: 3 tiers, highlighted middle tier with "Most Popular" ribbon, lucide `Check` feature checklist, outline CTA on the enterprise tier | Pilot / Growth / Scale with "Contact us" CTAs (no real prices); Growth elevated with navy border + ribbon + solid CTA; plain checklist with Check icons. |
| 13 | `OnboardingChecklist` | Hand-rolled (no 21st.dev reference) | Vertical step list with check icons, progress bar and “x of y steps complete” caption; renders the API's `steps[]` generically so new backend steps (e.g. the AI-gateway probe) appear with no UI change. |
| 14 | Admin `Queue` page | Hand-rolled | Two `StatCard`s (pending / failed jobs) plus a failed-jobs `DataTable` with truncated payload + exception columns and a per-row Retry action wired to `POST /api/admin/queue/retry/{id}`; row-level error banner on failure. |
| 12 | Landing footer | Minimal SaaS footer pattern (brand lockup + link row + copyright) | One-row footer: brand lockup, Features/Pricing/Sign-in links, © 2026 Thunder Nexus. |

## Design tokens

- Light theme only: page `#f6f7f9`, surfaces white, borders `slate-200`.
- Accent: Thunder Nexus deep navy scale (`--color-brand-*`, primary `brand-700 #213f91`, dark panel `brand-900 #1a2e5f`).
- Type: Inter via `next/font/google`; tight tracking on headings.
- Deliberately avoided: gradient orbs, purple/blue gradients, glassmorphism, heavy entrance animations.
