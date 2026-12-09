import type { Metadata } from "next";
import { PolicyShell } from "@/components/PolicyShell";

export const metadata: Metadata = {
  title: "Terms of Service — Thunder Bot",
  description:
    "Thunder Bot Terms of Service: what the service provides, acceptable use, subscription and billing terms, suspension, and liability.",
};

export default function Terms() {
  return (
    <PolicyShell eyebrow="Legal" title="Terms of Service" updated="October 3, 2026">
      <p>
        These Terms of Service (“Terms”) govern your use of Thunder Bot, an AI sales-assistant
        platform for Facebook Messenger operated by <strong>Thunder Nexus</strong> (“we”, “us”).
        By creating an account or using the service, you agree to these Terms.
      </p>

      <h2>1. The service</h2>
      <p>
        Thunder Bot provides a hosted dashboard and an AI chat assistant that replies to messages
        on Facebook Pages you connect. Features include product catalogs, cash-on-delivery order
        capture, coupon handling, broadcasts, automations, courier integrations, analytics, and
        subscription billing. We may add, change, or remove features over time; material changes
        will be communicated in the dashboard.
      </p>

      <h2>2. Accounts</h2>
      <ul>
        <li>You must provide accurate account information and keep your login credentials confidential.</li>
        <li>Accounts are issued per business (a “workspace”). You are responsible for all activity under your account.</li>
        <li>You must be at least 18 years old, or have a legal guardian's consent, to use the service.</li>
      </ul>

      <h2>3. Acceptable use</h2>
      <p>You agree not to:</p>
      <ul>
        <li>Use the service for spam, fraud, harassment, or any unlawful purpose.</li>
        <li>Connect Facebook Pages you do not administer, or misrepresent your business to customers.</li>
        <li>Attempt to access other workspaces' data, or probe, scan, or disrupt our infrastructure.</li>
        <li>Resell or white-label the service without a written agreement with Thunder Nexus.</li>
      </ul>
      <p>
        AI-generated replies are produced from your catalog, persona, and FAQs. You remain
        responsible for the accuracy of the business information you provide and for reviewing how
        the bot represents your business.
      </p>

      <h2>4. Subscriptions and billing</h2>
      <ul>
        <li>Plans (Free, Basic, Pro) are billed monthly in Bangladeshi Taka (৳), with usage limits as described on our billing documentation.</li>
        <li>Invoices are issued per billing period. Payment is due by the invoice due date.</li>
        <li>You may pay online (where enabled) or manually via mobile banking; manual payments require submitting the transaction ID and are activated after verification.</li>
        <li>Unpaid invoices follow a reminder schedule; subscriptions past due for an extended period may be suspended or expired.</li>
        <li>Plan upgrades take effect immediately (with an adjustment invoice for the price difference); downgrades take effect at the next billing cycle.</li>
      </ul>

      <h2>5. Cancellation and refunds</h2>
      <p>
        You may cancel at any time — immediately, or at the end of your current billing period
        (end-of-cycle cancellation keeps full access until the period ends). Refunds are handled
        under our <a href="/refund">Refund Policy</a>.
      </p>

      <h2>6. Suspension and termination</h2>
      <p>
        We may suspend or terminate your access if you breach these Terms, abuse the platform,
        fail to pay overdue invoices, or if required by Meta/Facebook or by law. On termination
        for cause, unused prepaid amounts are non-refundable. You may export your business data
        from the dashboard before cancellation takes effect.
      </p>

      <h2>7. Third-party services</h2>
      <p>
        Thunder Bot integrates with third parties (Meta/Facebook, courier providers, payment
        gateways). Their availability, terms, and data handling are their own responsibility; we
        are not liable for outages or policy changes on their side, though we will make reasonable
        efforts to keep integrations working.
      </p>

      <h2>8. Liability</h2>
      <p>
        The service is provided “as is”, without warranties of any kind. To the maximum extent
        permitted by law, Thunder Nexus is not liable for indirect, incidental, or consequential
        damages, including lost sales from bot downtime or AI reply errors. Our total liability for
        any claim is limited to the fees you paid in the three months preceding the claim.
      </p>

      <h2>9. Changes to these Terms</h2>
      <p>
        We may update these Terms from time to time. Material changes will be announced in the
        dashboard at least 7 days before taking effect. Continued use after the effective date
        constitutes acceptance.
      </p>

      <h2>10. Governing law</h2>
      <p>
        These Terms are governed by the laws of Bangladesh. Disputes will first be addressed
        through good-faith discussion; unresolved disputes fall under the jurisdiction of the
        courts of Dhaka, Bangladesh.
      </p>

      <h2>11. Contact</h2>
      <p>
        Questions about these Terms: use the support widget inside your dashboard (bottom-right
        corner on any client page) and we'll route you to the right person.
      </p>
    </PolicyShell>
  );
}
