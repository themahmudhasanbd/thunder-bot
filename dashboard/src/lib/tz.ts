// Timezone-aware date display helpers.
// Storage stays UTC everywhere — these only change what the dashboard renders.

export const DEFAULT_TZ = "Asia/Dhaka";
const TZ_STORAGE_KEY = "tb_tz";

export function getStoredTz(): string {
  try {
    const v = window.localStorage.getItem(TZ_STORAGE_KEY);
    if (v && v.trim()) return v.trim();
  } catch {
    /* storage unavailable */
  }
  return DEFAULT_TZ;
}

export function setStoredTz(tz: string): void {
  try {
    if (tz && tz.trim()) window.localStorage.setItem(TZ_STORAGE_KEY, tz.trim());
  } catch {
    /* storage unavailable */
  }
}

/** Same shape as formatDateTime ("04 Oct 2026, 14:30") but rendered in the given timezone. */
export function formatDateInTz(iso?: string | null, tz?: string): string {
  if (!iso) return "—";
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return "—";
  const zone = tz || (typeof window !== "undefined" ? getStoredTz() : DEFAULT_TZ);
  try {
    return d.toLocaleString("en-GB", {
      timeZone: zone,
      day: "2-digit",
      month: "short",
      year: "numeric",
      hour: "2-digit",
      minute: "2-digit",
    });
  } catch {
    // Unknown/invalid timezone — fall back to the browser default rendering.
    return d.toLocaleString("en-GB", {
      day: "2-digit",
      month: "short",
      year: "numeric",
      hour: "2-digit",
      minute: "2-digit",
    });
  }
}

/** Short date for filter labels etc. */
export function formatDayInTz(iso?: string | null, tz?: string): string {
  if (!iso) return "—";
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return "—";
  const zone = tz || (typeof window !== "undefined" ? getStoredTz() : DEFAULT_TZ);
  try {
    return d.toLocaleDateString("en-GB", {
      timeZone: zone,
      day: "numeric",
      month: "short",
      year: "numeric",
    });
  } catch {
    return d.toLocaleDateString("en-GB", { day: "numeric", month: "short", year: "numeric" });
  }
}

export const COMMON_TIMEZONES: { value: string; label: string }[] = [
  { value: "Asia/Dhaka", label: "Dhaka (GMT+6)" },
  { value: "Asia/Kolkata", label: "Kolkata (GMT+5:30)" },
  { value: "Asia/Karachi", label: "Karachi (GMT+5)" },
  { value: "Asia/Dubai", label: "Dubai (GMT+4)" },
  { value: "Asia/Riyadh", label: "Riyadh (GMT+3)" },
  { value: "Asia/Singapore", label: "Singapore (GMT+8)" },
  { value: "Asia/Kuala_Lumpur", label: "Kuala Lumpur (GMT+8)" },
  { value: "Asia/Jakarta", label: "Jakarta (GMT+7)" },
  { value: "Asia/Bangkok", label: "Bangkok (GMT+7)" },
  { value: "Asia/Manila", label: "Manila (GMT+8)" },
  { value: "Asia/Hong_Kong", label: "Hong Kong (GMT+8)" },
  { value: "Asia/Tokyo", label: "Tokyo (GMT+9)" },
  { value: "Asia/Seoul", label: "Seoul (GMT+9)" },
  { value: "Australia/Sydney", label: "Sydney (GMT+10/+11)" },
  { value: "Pacific/Auckland", label: "Auckland (GMT+12/+13)" },
  { value: "Europe/London", label: "London (GMT+0/+1)" },
  { value: "Europe/Paris", label: "Paris (GMT+1/+2)" },
  { value: "Europe/Berlin", label: "Berlin (GMT+1/+2)" },
  { value: "America/New_York", label: "New York (GMT-5/-4)" },
  { value: "America/Chicago", label: "Chicago (GMT-6/-5)" },
  { value: "America/Los_Angeles", label: "Los Angeles (GMT-8/-7)" },
  { value: "America/Toronto", label: "Toronto (GMT-5/-4)" },
  { value: "UTC", label: "UTC" },
];
