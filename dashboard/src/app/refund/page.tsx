import type { Metadata } from "next";
import { PolicyShell } from "@/components/PolicyShell";

export const metadata: Metadata = {
  title: "Refund Policy — Thunder Bot",
  description:
    "Thunder Bot Refund Policy: how cancellation works, when refunds apply for online and manual payments, and how to request one.",
};

export default function Refund() {
  return (
    <PolicyShell eyebrow="Legal" title="Refund & Cancellation Policy" updated="October 3, 2026">
      <p>
        Fair and simple: you can leave whenever you want, and if we charged you for something we
        didn't deliver, you get your money back.
      </p>

      <h2>1. Cancellation</h2>
      <ul>
        <li><strong>End of billing period (default):</strong> your subscription stays active until the current paid period ends, then it is not renewed. You keep full access until then.</li>
        <li><strong>Immediate:</strong> access stops right away. No partial refund for the remaining days of the current period.</li>
        <li>You can cancel from your Billing page or by asking our team through the in-dashboard support widget.</li>
        <li>Your workspace data (products, conversations, orders) remains available while the account exists; deleting the workspace removes operational data as described in the <a href="/privacy">Privacy Policy</a>.</li>
      </ul>

      <h2>2. When refunds apply</h2>
      <ul>
        <li><strong>Duplicate charges:</strong> if you were charged twice for the same invoice — online or manual — the duplicate is refunded in full, no questions asked.</li>
        <li><strong>Service not delivered:</strong> if a paid subscription was never activated (e.g. an online payment was confirmed by the gateway but our system failed to activate your plan), you get a full refund or immediate activation — your choice.</li>
        <li><strong>Manual payment verified in error:</strong> if a manual payment was rejected after you paid, or credited to the wrong workspace, the amount is refunded to your sender number or credited to your next invoice.</li>
        <li><strong>Plan changes:</strong> upgrades generate an adjustment invoice for the price difference only — you never pay for the same days twice. Downgrades take effect next cycle; the current period is not refunded.</li>
      </ul>

      <h2>3. When refunds don't apply</h2>
      <ul>
        <li>Subscription fees for a billing period that has already started and was fully delivered.</li>
        <li>Partial use — e.g. using the service for two weeks of a month and then cancelling.</li>
        <li>Free-plan usage, which costs nothing.</li>
        <li>Charges resulting from misuse or breach of the <a href="/terms">Terms of Service</a>.</li>
      </ul>

      <h2>4. How to request a refund</h2>
      <ul>
        <li>Open the support widget in your dashboard (bottom-right corner) and choose a billing topic.</li>
        <li>Include your <strong>invoice number</strong> (e.g. INV-2026-0001), the amount, payment method, and — for manual payments — the TrxID.</li>
        <li>We review requests within <strong>3 business days</strong> and respond with a decision.</li>
        <li>Approved refunds are processed within <strong>7–10 business days</strong>: online payments go back through the original payment method; manual payments are returned via mobile banking to the sender number on record.</li>
      </ul>

      <h2>5. Chargebacks</h2>
      <p>
        If you dispute a card payment with your bank instead of contacting us first, we may suspend
        the workspace while the dispute is investigated. Talk to us first — genuine billing mistakes
        are fixed faster through support than through a chargeback.
      </p>

      <h2>6. Changes to this policy</h2>
      <p>
        Material changes will be announced in the dashboard before taking effect.
      </p>
    </PolicyShell>
  );
}
