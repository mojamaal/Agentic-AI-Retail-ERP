<div align="center">

# Calimax AI: Agentic Retail ERP

**An omnichannel retail ERP where an AI copilot and a team of specialised agents analyse the business, prepare actions and carry them out with human approval.**

![PHP](https://img.shields.io/badge/PHP-8.2-777BB4?logo=php&logoColor=white)
![MariaDB](https://img.shields.io/badge/MariaDB-10.4-003545?logo=mariadb&logoColor=white)
![JavaScript](https://img.shields.io/badge/JavaScript-Vanilla-F7DF1E?logo=javascript&logoColor=black)
![Gemini](https://img.shields.io/badge/Gemini-3%20Flash-4285F4?logo=googlegemini&logoColor=white)
![Memory](https://img.shields.io/badge/Memory-TencentDB%20Agent%20Memory-0052D9)
![License](https://img.shields.io/badge/License-All%20Rights%20Reserved-lightgrey)

Designed and engineered by **Mohammed Jamaal Rushdi**, AI Full Stack Engineer

<img src="docs/screenshots/dashboard.png" alt="Dashboard with the AI daily briefing" width="900">

</div>

> **© 2026 Mohammed Jamaal Rushdi. All Rights Reserved.** This repository is public for **portfolio review only**. It is not open source. See [LICENSE](LICENSE).

---

## The idea

A retailer with several shops, a warehouse and online sales usually has the data to answer its most important questions, but the answers are buried across dozens of screens.

Calimax AI lets an owner simply ask:

> *"Which products are selling well but are at risk of running out in the next seven days?"*

It retrieves live sales and stock data, shows the supporting figures, and can then prepare the purchase requisition, with the supplier comparison and budget check, ready for a manager to approve.

The demo company, **ABC Retail**, is a fictional Sri Lankan retailer with stores in Colombo, Kandy and Galle, a central warehouse and an online store.

## Project at a glance

| | |
|---|---|
| **Scope** | A complete retail business system: buying, stock, selling, fulfilment, service, accounting, payroll and an AI layer |
| **Code** | 19,000+ lines of PHP, JavaScript, SQL and CSS, with no application framework |
| **Data model** | 82 relational tables |
| **AI tooling** | 57 permission-aware business tools: 39 for analysis and prediction, 18 for actions |
| **Agents** | 8 specialist agents coordinated by an orchestrating copilot |
| **Forecasting** | Back-tested demand and revenue forecasts that drive reorder, transfer, markdown and cash recommendations |
| **Access control** | 10 job roles over 51 granular permissions, with branch isolation |

## See it in action

<table>
<tr>
<td width="50%"><img src="docs/screenshots/copilot-dock.png" alt="Copilot dock"><p align="center"><b>Copilot on every screen</b><br>Context-aware, one keystroke away</p></td>
<td width="50%"><img src="docs/screenshots/ai-assistant.png" alt="AI assistant"><p align="center"><b>Chat workspace</b><br>History, charts, tables and CSV export</p></td>
</tr>
<tr>
<td><img src="docs/screenshots/ai-agents.png" alt="AI agent approvals"><p align="center"><b>Agents with human approval</b><br>Every proposal explains its reasoning</p></td>
<td><img src="docs/screenshots/insights.png" alt="Business insights"><p align="center"><b>Business insights</b><br>Replenishment, transfers, margins, suppliers</p></td>
</tr>
<tr>
<td><img src="docs/screenshots/pos.png" alt="Point of sale"><p align="center"><b>Point of sale</b><br>Promotions, loyalty and offline selling</p></td>
<td><img src="docs/screenshots/warehouse.png" alt="Warehouse"><p align="center"><b>Warehouse</b><br>Receiving, put-away, picking and dispatch</p></td>
</tr>
</table>

---

## AI engineering

### From question to approved action

```mermaid
flowchart LR
    U([User: text or voice]) --> O[Copilot orchestrator]
    M[(Agent memory)] <--> O
    O -->|function calling| T{Permission-checked tools}
    T -->|read| D[(ERP data)]
    T -->|action| P[Validated proposal and preview]
    P --> A{Human approval}
    A -->|approve| X[Transactional execution]
    X --> D
    X --> L[Audit log and undo]
    B[Background agents] --> I[Daily briefing] --> U
    B --> P
```

### What makes it agentic

- **Tool-grounded answers.** The model sees business data only through typed tools that run real queries, with instructions to quote figures and to separate recorded facts from possible explanations.
- **Safe by design.** Every change is split into *prepare → preview → approve → execute → undo*. High-impact actions such as money, prices and outgoing messages always wait for a person.
- **Adjustable autonomy.** Each user chooses *ask first*, *run safe tasks* or *run routine tasks*, capped by a company-wide limit.
- **Same security as the app.** The AI runs with the signed-in user's permissions and branch scope. A cashier cannot ask it for the profit and loss statement.
- **Proactive agents.** Inventory, procurement, sales, pricing, customer, order, finance and store-operations agents monitor conditions with deterministic rules, raise issues and prepare proposals.
- **Cross-department workflows.** A stock-out risk triggers demand analysis, supplier comparison and a budget check, then produces one explained requisition.
- **Voice commands.** Press the microphone, speak and press Done. Audio is captured through an AudioWorklet, transcribed on the server so the API key never reaches the browser, and answered in text with the same tables, charts and approval cards as a typed question.
- **Long-term memory.** TencentDB Agent Memory for layered recall, with a built-in fallback so the copilot keeps working without it.
- **Graceful degradation.** Without a model key, common questions are still routed to the same tools and answered from live data.

### Forecasting and recommendations

Written in plain PHP, recalculated daily, and open to inspection on the **Forecasting** page.

- **Predicts** demand per product, revenue per location, cash balance and customers who are overdue against their own buying rhythm.
- **Models** a blend of moving-average, exponential-smoothing, damped-trend and intermittent-demand methods, with calendar effects fitted by ridge regression. Days lost to stock-outs are not read as zero demand.
- **Prescribes** what to order, how much and from whom (safety stock for a chosen service level, lead times, stock already on order), what to move between stores, and what to discount or hold.
- **Checks itself** on recent weeks that were not used to choose the models, against a simple 30-day average.
- **Declines to guess.** The churn model is used only if it ranks unseen customers well enough; otherwise a transparent rule replaces it.

Back-test on the bundled demo data (latest 8 weeks, error on 2-week totals, lower is better):

| Forecast | This system | Simple 30-day average |
|---|---|---|
| Units per product | 11.2% | 12.1% |
| Revenue per location | 14.6% | 14.6% |
| Revenue, whole business | 8.4% | 7.1% |

The demo data is generated, so these figures show that the method works end to end, not how accurate it would be for a real retailer. It holds one year of history, and price elasticity is a configurable assumption.

### Things you can ask

| Area | Example |
|---|---|
| Inventory | *Find products that are out of stock in Kandy but available in Colombo* |
| Procurement | *Which suppliers increased their prices in the last three months?* |
| Sales | *Compare our three stores this month. Which is under-performing and why?* |
| Pricing | *What can we promote without going below our minimum margin?* |
| Customers | *Which frequent buyers have not purchased in 90 days?* |
| Finance | *Which supplier invoices are due in the next seven days?* |
| Forecasting | *What will we run out of, and what should we order today?* |
| Actions | *Prepare a transfer of 10 dinner sets from Colombo to Kandy* |

---

## Retail platform

| Module | Capabilities |
|---|---|
| **Products and suppliers** | Variants, specifications, warranty, status, supplier price lists and history, delivery scorecards |
| **Procurement** | Requisitions, approvals, purchase orders, goods receipt, invoice matching, payments, budgets |
| **Inventory** | Per-location stock, reservations, transfer requests, adjustments, blind counts, full movement ledger |
| **Warehouse** | Bins, receiving, put-away, picking, packing, dispatch, returns inspection |
| **Point of sale** | Barcode-first selling, split payments, held carts, cash shifts, receipts, offline mode |
| **Omnichannel orders** | Online, WhatsApp, social and marketplace channels, backorders, click and collect, delivery |
| **Pricing and loyalty** | Percentage, fixed, buy-X-get-Y and bundle offers, coupons, margin guard, points |
| **Customers and service** | Segments, retention, consent-aware campaigns, complaints, warranty and repair tickets |
| **Finance** | Double-entry ledger, financial statements, bank reconciliation, fixed assets, receivables, payables |
| **People** | Employees, roster, attendance, leave, payroll with EPF and ETF |
| **Management** | Dashboards, daily briefing, forecasting, branch comparison, reports, tasks, audit trail |

---

## Engineering decisions worth a look

| Challenge | Approach | Where |
|---|---|---|
| Two tills selling the last item | Transactions with row-level locks; reserved stock excluded from what can be sold | [api/pos_checkout.php](api/pos_checkout.php), [includes/commerce.php](includes/commerce.php) |
| Selling without internet | Service worker, local sale queue and idempotent client references; conflicts held for review | [assets/js/pos.js](assets/js/pos.js), [sw.js](sw.js) |
| A client that cannot be trusted | Prices, promotions, tax and limits recalculated on the server | [api/pos_checkout.php](api/pos_checkout.php) |
| Books that always balance | Ledger derived idempotently from source documents, one journal entry per document | [includes/accounting.php](includes/accounting.php) |
| Forecasts that can be trusted | Rolling-origin back-testing with separate model-selection and holdout windows | [includes/forecast/](includes/forecast/) |
| Letting a model change business data | Typed tools, validation, approval lifecycle and double-execution protection | [includes/ai/agent.php](includes/ai/agent.php) |
| Voice that stays safe | Push-to-talk capture, server-side transcription and the same permission checks as typing | [api/ai.php](api/ai.php), [assets/js/copilot.js](assets/js/copilot.js) |
| Revenue is not profit | Item cost snapshotted on every sale line, with weighted-average costing | [includes/functions.php](includes/functions.php), [includes/finance.php](includes/finance.php) |
| Safe schema evolution | Idempotent migrations that can be re-run at any time | [database/migrate.php](database/migrate.php) |

**Security:** CSRF protection, escaped output, prepared statements, hashed passwords, login lockout, least-privilege roles, branch isolation, formula-safe CSV export and a full audit trail.

## Tech stack

| Layer | Technology |
|---|---|
| Backend | PHP 8.2, PDO |
| Database | MariaDB 10.4 / MySQL |
| Frontend | Vanilla JavaScript, custom CSS design system, SVG charts, Service Worker, Web Audio |
| AI | Gemini 3 Flash (function calling, speech transcription), TencentDB Agent Memory |
| Runtime | Apache (XAMPP); Node.js 22.16+ for the optional memory service |

```
├── api/              JSON endpoints (POS, search, AI)
├── includes/         Domain engines: stock, commerce, procurement, finance, accounting, analytics
│   ├── ai/           Orchestrator, tools, background agents, memory, model client
│   └── forecast/     Demand models, back-testing, recommendations
├── pos/ orders/ inventory/ purchase/ customers/ promotions/ service/ finance/ hr/ reports/
├── database/         Schema, migrations, installer, demo-data generator
├── memory-gateway/   Local long-term memory service
└── cron/             Scheduled agent runs
```

---

## Running it locally

*For evaluation with the owner's permission only.*

```bash
git clone https://github.com/mojamaal/Agentic-AI-Retail-ERP.git calipos-ai   # inside htdocs
cd calipos-ai
php database/install.php          # creates the `calipos-ai` database with demo data
cp .env.example .env              # add your GEMINI_API_KEY
```

Optional long-term memory: `cd memory-gateway && npm install --omit=dev && npm start`

Open `http://localhost/calipos-ai` and sign in with `admin` / `admin123`. Staff accounts (`manager.kdy`, `procurement`, `finance`, `cashier.cmb`) use `Demo@1234`.

> These are demo credentials. Change them, and use HTTPS, before any real deployment. With an API key set, conversation content is sent to the model provider.

## Roadmap

- Customer-facing storefront with payment gateway and courier integration
- Automated e-mail and SMS delivery from the message outbox
- Batch and expiry tracking, and serial capture at the till
- Income tax (PAYE) in payroll

---

## About me

I'm **Mohammed Jamaal Rushdi**, an **AI Full Stack Engineer**. I build software where AI does useful work inside a real business, not just chat beside it.

My focus is the whole path: understanding how a business actually runs, modelling its data, writing dependable backend logic, designing interfaces people can use without training, and then adding agents that act safely on top.

**What this project shows**

| Strength | Evidence in this repository |
|---|---|
| **Agentic AI engineering** | Function calling, multi-agent workflows, human-in-the-loop approval, memory, voice commands |
| **Applied ML** | Time-series forecasting, back-testing, inventory optimisation, honest reporting of model limits |
| **Full stack delivery** | Database to UI: schema, business engines, APIs, responsive interface, offline support |
| **Domain thinking** | Retail rules such as reservations, goods receipt before stock, margin floors and invoice matching |
| **Responsible AI** | Permission-aware tools, autonomy limits, audit trails, undo and secrets kept server-side |
| **Product and UX design** | A consistent design system and plain-language workflows for non-technical staff |

I'm open to **AI engineering and full stack roles**, and to interesting product work. If you're building something where AI has to be useful *and* trustworthy, I'd like to hear about it.

**Connect:** [github.com/mojamaal](https://github.com/mojamaal)

---

<div align="center">

© 2026 Mohammed Jamaal Rushdi. All Rights Reserved. See [LICENSE](LICENSE).

</div>
