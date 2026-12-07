# Contributing to Tynbook Backend (`tynbook-be`)

Thank you for reviewing **Tynbook**, a commercial SaaS invoicing platform built and operated by **Keviloq**. While the source code is publicly visible for inspection and controlled collaboration, `tynbook-be` is governed by a strict proprietary source-available [LICENSE](./LICENSE).

Please read the **Contributor License Agreement (CLA)** and backend workflow rules below before opening an issue or submitting a Pull Request.

---

## 1. Binding Contributor License Agreement (CLA)

By submitting any Contribution to **Asonta Kelvin (trading as Keviloq)** through the official `tynbook-be` GitHub repository—whether via Pull Request, commit, patch, issue report, security disclosure, or documentation edit—you legally agree to the following terms:

1. **Definition of Contribution:** "Contribution" means any original work of authorship, source code, database migration, API endpoint, documentation, test, or technical suggestion that you intentionally submit for inclusion in or improvement of Tynbook.
2. **Grant of Commercial & Exploitation Rights:** You hereby grant to **Asonta Kelvin (trading as Keviloq)**, and his successors, assigns, and licensees, a perpetual, worldwide, non-exclusive, irrevocable, royalty-free, fully paid-up, transferable, and sublicensable license to reproduce, prepare derivative works of, publicly display, publicly perform, distribute, host, operate, and **commercialize** your Contribution (and any modifications thereof) as part of Tynbook or any other current or future commercial or non-commercial Keviloq product or service.
3. **Patent Grant:** To the extent your Contribution embodies or relies upon any patent claims owned or licensable by you, you grant Asonta Kelvin (trading as Keviloq) a perpetual, worldwide, non-exclusive, irrevocable, royalty-free, transferable, and sublicensable patent license to make, have made, use, offer to sell, sell, import, and otherwise commercialize your Contribution.
4. **Retention of Ownership:** You retain copyright ownership of your original Contribution. Granting these commercial rights does not prevent you from separately using your own standalone original code elsewhere, provided you do not incorporate or distribute proprietary Tynbook code covered by the [LICENSE](./LICENSE).
5. **Effective Time & GitHub Submissions:** This grant takes effect automatically at the exact moment you submit a Pull Request, comment, issue, or patch to the official `tynbook-be` repository on GitHub.
6. **Representations & Authority:** You represent and warrant that:
   - Your Contribution is your original creation, or you possess full legal authority to grant the rights above;
   - Your Contribution does not infringe any third-party copyright, patent, trade secret, or license obligation (including copyleft licenses incompatible with proprietary commercialization); and
   - If your work was created in the course of employment, your employer has waived rights to the Contribution or authorized you to submit it under these terms.
7. **No Obligation to Accept or Use:** Submitting a Contribution does not obligate Keviloq to review, merge, maintain, or deploy your Contribution.

*If you do not agree to every term of this CLA, do not submit Pull Requests, patches, or code suggestions to this repository.*

---

## 2. Backend Development & Contribution Workflow

All local testing and Pull Request preparation must remain strictly compliant with the [LICENSE](./LICENSE):

1. **Private Local Environment Only:** Run the API, database, and queue workers strictly on your private local machine. Do not expose local ports via public tunnels (e.g., ngrok) or deploy instances to cloud servers.
2. **Open an Issue First:** Before changing database schemas, authentication flows, or core invoicing logic, open a GitHub Issue to confirm alignment with Tynbook's architecture.
3. **Never Commit Secrets:** Do not include `.env` files, API keys, payment gateway credentials, or sample production data in commits or Pull Requests.
4. **Focused Pull Requests:**
   - Branch off `main` using a clear name (e.g., `fix/invoice-tax-calculation` or `feat/webhook-signature-check`).
   - Keep each Pull Request focused on a single logical change and include unit or feature tests covering new behavior.
   - Ensure the full automated test suite passes locally before requesting review.

---

## 3. Security & Responsible Disclosure

Because Tynbook handles invoicing and financial workflows, potential security vulnerabilities require immediate, private handling. **Do not open a public GitHub Issue, Pull Request, or discussion for security concerns.**

1. **Immediate Private Reporting:** For suspected vulnerabilities in payment flows, authentication, data handling, or infrastructure, report the issue privately using the contact channels or Private Vulnerability Reporting instructions in [SECURITY.md](./SECURITY.md).
2. **Local Testing Only (No Live Probing):** Consistent with the [LICENSE](./LICENSE), security research and testing must be conducted strictly against a private, local development environment. Testing, scanning, or probing live Tynbook production servers, APIs, or user accounts is strictly prohibited.
3. **Strict Confidentiality:** Do not disclose or discuss suspected vulnerabilities publicly until Keviloq confirms the issue has been resolved and deployed.
4. **Scope & Contribution Terms:** This policy covers the API server, database migrations, authentication and authorization logic, webhook handlers, payment gateway integrations, and credential management. Any proof-of-concept code or suggested fixes submitted through private security channels remain subject to the Contributor License Agreement in Section 1.
