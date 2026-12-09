import type { Metadata } from "next";
import { PolicyShell } from "@/components/PolicyShell";

export const metadata: Metadata = {
  title: "Privacy Policy — Thunder Bot",
  description:
    "Thunder Bot Privacy Policy: what data we collect (account, Facebook Page, chat messages, orders), why, how it's stored, and your rights.",
};

export default function Privacy() {
  return (
    <PolicyShell eyebrow="Legal" title="Privacy Policy" updated="October 3, 2026">
      <p>
        Thunder Bot (“we”, operated by <strong>Thunder Nexus</strong>) helps businesses talk to
        their customers on Facebook Messenger. This policy explains what data we collect, why, and
        what rights you have. It covers both merchants (dashboard users) and end customers (people
        who chat with a connected Page).
      </p>

      <h2>1. Data we collect</h2>
      <p><strong>From merchants (you):</strong></p>
      <ul>
        <li>Account details: name, email address, login credentials (stored hashed).</li>
        <li>Business profile: workspace name, product catalog, bot persona, FAQs, settings.</li>
        <li>Facebook Page data: Page ID, Page name, and the Page access token — tokens are stored encrypted and are never shown back in full.</li>
        <li>Billing data: invoices, payment claims (method, transaction ID, sender number, amount), receipts, subscription history.</li>
        <li>Support interactions: messages you send through the in-dashboard support assistant.</li>
      </ul>
      <p><strong>From end customers (via Messenger):</strong></p>
      <ul>
        <li>Chat messages with the Page, needed for the AI to reply and for you to review conversations.</li>
        <li>Non-sensitive remembered facts (e.g. delivery area, size preference) used to personalize replies.</li>
        <li>Order details the customer provides: name, phone number, delivery address, ordered items.</li>
      </ul>
      <p>
        We do <strong>not</strong> collect payment card numbers, banking credentials, or government
        IDs. Online subscription payments are processed by the payment gateway; we only receive
        confirmation (status, amount, transaction reference).
      </p>

      <h2>2. Why we collect it</h2>
      <ul>
        <li>To operate the service: replying to chats, creating orders, billing, and support.</li>
        <li>To improve reply quality: conversation analytics, unanswered-question review, AI usage metering.</li>
        <li>To keep the platform safe: rate limiting, abuse detection, audit logs of administrative actions.</li>
        <li>To communicate: billing reminders, trial/expiry notices, and service announcements by email.</li>
      </ul>

      <h2>3. Who can see your data</h2>
      <ul>
        <li><strong>You:</strong> your workspace data is strictly scoped — you can only see your own business's data.</li>
        <li><strong>Thunder Nexus staff:</strong> platform administrators may access workspace data when needed for support, billing verification, or platform operations. All administrative billing actions are recorded in an audit log.</li>
        <li><strong>Processors:</strong> Meta (to send/receive Messenger messages), your connected courier providers, and the payment gateway — only the data each needs to perform its function.</li>
      </ul>
      <p>We never sell personal data and never share it with third parties for their marketing.</p>

      <h2>4. Data retention</h2>
      <ul>
        <li>Workspace data (products, conversations, orders) is kept while your account is active.</li>
        <li>Billing records (invoices, receipts, audit logs) are retained as required for accounting and tax purposes.</li>
        <li>When a workspace is deleted, its operational data is removed; billing records may be retained in anonymized or legally-required form.</li>
      </ul>

      <h2>5. Your rights</h2>
      <p>
        You may request a copy of your data, corrections, or deletion of your workspace data at any
        time via the support widget in your dashboard. End customers who chatted with your Page can
        ask you (the merchant) or us to delete their conversation data; verified requests are
        honored within 30 days.
      </p>

      <h2>6. Security</h2>
      <p>
        We use encrypted connections (HTTPS), encrypted storage for Page access tokens, hashed
        passwords, rate-limited authentication, and workspace-scoped access control. No system is
        perfectly secure; if we discover a breach affecting your data, we will notify you promptly.
      </p>

      <h2>7. Cookies</h2>
      <p>
        The dashboard uses essential cookies/local storage only: your login session and UI
        preferences. We do not use advertising or cross-site tracking cookies.
      </p>

      <h2>8. Changes to this policy</h2>
      <p>
        Material changes will be announced in the dashboard before taking effect. Continued use of
        the service after the effective date constitutes acceptance.
      </p>

      <h2>9. Contact</h2>
      <p>
        Privacy questions or deletion requests: use the support widget inside your dashboard
        (bottom-right corner on any client page).
      </p>
    </PolicyShell>
  );
}
