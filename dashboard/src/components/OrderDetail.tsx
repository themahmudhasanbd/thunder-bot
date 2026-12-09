"use client";

import { useEffect, useState } from "react";
import { Package } from "lucide-react";
import {api, friendlyError, displayName} from "@/lib/api";
import { formatDateInTz } from "@/lib/tz";
import {
  ORDER_STATUSES,
  formatTaka,
  orderAddress,
  orderItemName,
  orderTone,
  type Order,
} from "@/lib/domain";
import { Modal, ConfirmDialog } from "./ui/Modal";
import { Field, Input, Select } from "./ui/Field";
import { Button } from "./ui/Button";
import { Badge } from "./ui/Badge";
import { LoadingPanel } from "./ui/Spinner";

interface OrderDetailModalProps {
  orderId: number | string | null;
  detailPath: (id: number | string) => string;
  updatePath: (id: number | string) => string;
  onClose: () => void;
  onUpdated: () => void;
}

/** Order detail with line items, address, and a status changer. */
export function OrderDetailModal({ orderId, detailPath, updatePath, onClose, onUpdated }: OrderDetailModalProps) {
  const [order, setOrder] = useState<Order | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [status, setStatus] = useState<string>("");
  const [shipping, setShipping] = useState(false);
  const [cancelling, setCancelling] = useState(false);
  const [shipError, setShipError] = useState<string | null>(null);
  const [advAmount, setAdvAmount] = useState("200");
  const [requesting, setRequesting] = useState(false);
  const [advError, setAdvError] = useState<string | null>(null);
  const [payUrl, setPayUrl] = useState<string | null>(null);
  const [copiedPay, setCopiedPay] = useState(false);
  const [saving, setSaving] = useState(false);
  const [saveError, setSaveError] = useState<string | null>(null);
  const [confirmCancel, setConfirmCancel] = useState(false);

  useEffect(() => {
    if (orderId === null) return;
    let alive = true;
    (async () => {
      setLoading(true);
      setError(null);
      try {
        const res = await api<unknown>(detailPath(orderId));
        if (!alive) return;
        const o = ((res as { order?: Order }).order ?? res) as Order;
        setOrder(o);
        setStatus(String(o.status ?? "pending"));
      } catch (e) {
        if (alive) setError(friendlyError(e));
      } finally {
        if (alive) setLoading(false);
      }
    })();
    return () => {
      alive = false;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [orderId]);

  const requestAdvance = async () => {
    if (!order) return;
    setAdvError(null);
    setPayUrl(null);
    setRequesting(true);
    try {
      const res = await api<{ pay_url?: string; message?: string }>(
        `/api/client/orders/${order.id}/payment-request`,
        { method: "POST", body: JSON.stringify({ amount: Number(advAmount) || 200 }) }
      );
      if (res.pay_url) {
        setPayUrl(res.pay_url);
        setOrder((o) => (o ? { ...o, advance_status: "pending" } : o));
        onUpdated();
      } else {
        setAdvError(res.message ?? "Could not create the payment request.");
      }
    } catch (e) {
      setAdvError(friendlyError(e));
    } finally {
      setRequesting(false);
    }
  };

  const copyPayUrl = async () => {
    if (!payUrl) return;
    try {
      await navigator.clipboard.writeText(payUrl);
      setCopiedPay(true);
      window.setTimeout(() => setCopiedPay(false), 1500);
    } catch {
      /* clipboard unavailable */
    }
  };

  const bookShipment = async () => {
    if (!order) return;
    setShipError(null);
    setShipping(true);
    try {
      const res = await api<{ tracking_id?: string; message?: string }>(
        `/api/client/orders/${order.id}/ship`,
        { method: "POST", body: JSON.stringify({}) }
      );
      if (res.tracking_id) {
        setOrder((o) =>
          o ? { ...o, courier_tracking_id: res.tracking_id, courier_status: "booked" } : o
        );
        onUpdated();
      } else {
        setShipError(res.message ?? "Booking failed.");
      }
    } catch (e) {
      setShipError(friendlyError(e));
    } finally {
      setShipping(false);
    }
  };

  const cancelShipment = async () => {
    if (!order) return;
    setConfirmCancel(true);
  };

  const doCancelShipment = async () => {
    if (!order) return;
    setConfirmCancel(false);
    setShipError(null);
    setCancelling(true);
    try {
      const res = await api<{ courier_status?: string; message?: string }>(
        `/api/client/orders/${order.id}/cancel-shipment`,
        { method: "POST", body: JSON.stringify({}) }
      );
      if (res.courier_status) {
        setOrder((o) => (o ? { ...o, courier_status: res.courier_status } : o));
        onUpdated();
      } else {
        setShipError(res.message ?? "Cancellation failed.");
      }
    } catch (e) {
      setShipError(friendlyError(e));
    } finally {
      setCancelling(false);
    }
  };

  const saveStatus = async () => {
    if (orderId === null) return;
    setSaving(true);
    setSaveError(null);
    try {
      await api(updatePath(orderId), {
        method: "PUT",
        body: JSON.stringify({ status }),
      });
      setOrder((o) => (o ? { ...o, status } : o));
      onUpdated();
    } catch (e) {
      setSaveError(friendlyError(e));
    } finally {
      setSaving(false);
    }
  };

  const items = Array.isArray(order?.items) ? order!.items : [];

  return (
    <Modal
      open={orderId !== null}
      onClose={onClose}
      title={order ? `Order ${displayName(order.order_number, `#${order.id}`)}` : "Order"}
      description={order?.created_at ? formatDateInTz(order.created_at) : undefined}
    >
      {loading && <LoadingPanel label="Loading order…" />}
      {!loading && error && (
        <p className="rounded-lg bg-red-50 p-3 text-sm text-red-700 ring-1 ring-inset ring-red-100" role="alert">
          {error}
        </p>
      )}
      {!loading && !error && order && (
        <div className="space-y-5">
          <div className="flex items-center justify-between gap-3">
            <div>
              <p className="text-sm font-semibold text-slate-900">{displayName(order.customer_name, "Unknown customer")}</p>
              <p className="text-sm text-slate-500">{displayName(order.customer_phone, "—")}</p>
            </div>
            <Badge tone={orderTone(order.status)}>{String(order.status ?? "pending")}</Badge>
          </div>

          <div>
            <p className="mb-1.5 text-xs font-semibold uppercase tracking-wider text-slate-500">Delivery address</p>
            <p className="text-sm text-slate-700">{orderAddress(order)}</p>
          </div>

          <div>
            <p className="mb-1.5 text-xs font-semibold uppercase tracking-wider text-slate-500">
              Items ({items.length})
            </p>
            {items.length === 0 ? (
              <div className="flex items-center gap-2 rounded-lg bg-slate-50 p-3 text-sm text-slate-500">
                <Package className="h-4 w-4" aria-hidden />
                No line items recorded for this order.
              </div>
            ) : (
              <ul className="divide-y divide-slate-100 rounded-lg border border-slate-200">
                {items.map((it, i) => {
                  const qty = Number(it.quantity ?? it.qty ?? 1) || 1;
                  const price = Number(it.price ?? 0) || 0;
                  return (
                    <li key={i} className="flex items-center justify-between gap-3 px-4 py-2.5 text-sm">
                      <span className="min-w-0">
                        <span className="block truncate font-medium text-slate-900">{orderItemName(it)}</span>
                        <span className="text-xs text-slate-500">Qty {qty}</span>
                      </span>
                      <span className="whitespace-nowrap font-medium text-slate-900">{formatTaka(price * qty)}</span>
                    </li>
                  );
                })}
              </ul>
            )}
            <div className="mt-2 flex items-center justify-between px-1 text-sm">
              <span className="font-medium text-slate-500">Total</span>
              <span className="text-base font-semibold text-slate-900">{formatTaka(order.total)}</span>
            </div>
          </div>

          <div className="border-t border-slate-100 pt-4">
            <p className="mb-1.5 text-xs font-semibold uppercase tracking-wider text-slate-500">
              Advance payment
            </p>
            {order.advance_status && order.advance_status !== "none" ? (
              <div className="flex items-center justify-between gap-3 rounded-lg bg-slate-50 px-4 py-3">
                <p className="text-sm text-slate-700">
                  ৳{Number(order.advance_amount ?? 0).toLocaleString("en-US")} requested
                </p>
                <Badge tone={order.advance_status === "paid" ? "success" : "warning"}>
                  {String(order.advance_status)}
                </Badge>
              </div>
            ) : payUrl ? (
              <div className="rounded-lg bg-green-50 p-3 ring-1 ring-inset ring-green-100">
                <p className="text-sm font-medium text-green-900">Payment link ready</p>
                <p className="mt-1 break-all font-mono text-xs text-green-800">{payUrl}</p>
                <Button size="sm" variant="secondary" className="mt-2" onClick={copyPayUrl}>
                  {copiedPay ? "Copied" : "Copy link"}
                </Button>
              </div>
            ) : (
              <div>
                <p className="mb-2 text-sm text-slate-500">
                  Ask for a bKash / Nagad / Rocket advance to confirm this order.
                </p>
                {advError && (
                  <p className="mb-2 rounded-lg bg-red-50 p-2.5 text-sm text-red-700" role="alert">
                    {advError}
                  </p>
                )}
                <div className="flex items-center gap-2">
                  <Input
                    value={advAmount}
                    onChange={(e) => setAdvAmount(e.target.value)}
                    inputMode="numeric"
                    className="w-28"
                    aria-label="Advance amount in taka"
                  />
                  <Button size="sm" onClick={requestAdvance} disabled={requesting}>
                    {requesting ? "Creating…" : "Request advance"}
                  </Button>
                </div>
              </div>
            )}
          </div>

          <div className="border-t border-slate-100 pt-4">
            <p className="mb-1.5 text-xs font-semibold uppercase tracking-wider text-slate-500">
              Courier
            </p>
            {order.courier_tracking_id ? (
              <div className="flex items-center justify-between gap-3 rounded-lg bg-slate-50 px-4 py-3">
                <div>
                  <p className="font-mono text-sm font-semibold text-slate-900">
                    {String(order.courier_tracking_id)}
                  </p>
                  <p className="text-xs text-slate-500">
                    {String(order.courier_provider ?? "courier")}
                    {order.courier_status ? ` · ${String(order.courier_status)}` : ""}
                  </p>
                  {shipError && (
                    <p className="mt-1 text-xs text-red-600" role="alert">
                      {shipError}
                    </p>
                  )}
                </div>
                <div className="flex flex-col items-end gap-2">
                  <Badge tone="info">booked</Badge>
                  {!["delivered", "cancelled", "cancel_requested"].includes(
                    String(order.courier_status ?? "")
                  ) && (
                    <Button
                      size="sm"
                      variant="secondary"
                      onClick={cancelShipment}
                      disabled={cancelling}
                    >
                      {cancelling ? "Cancelling…" : "Cancel shipment"}
                    </Button>
                  )}
                </div>
              </div>
            ) : (
              <div>
                <p className="mb-2 text-sm text-slate-500">
                  Book a pickup with your connected courier.
                </p>
                {shipError && (
                  <p className="mb-2 rounded-lg bg-red-50 p-2.5 text-sm text-red-700" role="alert">
                    {shipError}
                  </p>
                )}
                <Button size="sm" onClick={bookShipment} disabled={shipping}>
                  {shipping ? "Booking…" : "Book courier shipment"}
                </Button>
              </div>
            )}
          </div>

          <div className="border-t border-slate-100 pt-4">
            <Field label="Order status">
              <Select value={status} onChange={(e) => setStatus(e.target.value)}>
                {ORDER_STATUSES.map((s) => (
                  <option key={s} value={s}>
                    {s.charAt(0).toUpperCase() + s.slice(1)}
                  </option>
                ))}
              </Select>
            </Field>
            {saveError && (
              <p className="mt-2 rounded-lg bg-red-50 p-3 text-sm text-red-700 ring-1 ring-inset ring-red-100" role="alert">
                {saveError}
              </p>
            )}
            <div className="mt-3 flex justify-end gap-2">
              <Button variant="secondary" onClick={onClose}>
                Close
              </Button>
              <Button onClick={saveStatus} loading={saving} disabled={status === String(order.status ?? "pending")}>
                Update status
              </Button>
            </div>
          </div>
        </div>
      )}
      <ConfirmDialog
        open={confirmCancel}
        onClose={() => setConfirmCancel(false)}
        onConfirm={doCancelShipment}
        title="Cancel shipment?"
        message="This asks the courier to cancel the pickup. The order itself stays as-is."
        confirmLabel="Cancel shipment"
        danger
        loading={cancelling}
      />
    </Modal>
  );
}
