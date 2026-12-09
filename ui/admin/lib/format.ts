/**
 * Dates as the server sends them: `YYYY-MM-DD` for a day, `YYYY-MM-DD HH:MM:SS`
 * for a moment, and null for "has not happened". Null is an em dash, never an
 * epoch: formatting an absent value is how "01/01/1970" gets printed.
 */
export function formatDay(value: string | null): string {
  if (value === null || value === "") return "—";

  const parsed = new Date(value.length === 10 ? `${value}T00:00:00` : value.replace(" ", "T"));
  if (Number.isNaN(parsed.getTime())) return value;

  return parsed.toLocaleDateString("fr-FR", { day: "2-digit", month: "short", year: "numeric" });
}

export function formatMoment(value: string | null): string {
  if (value === null || value === "") return "—";

  const parsed = new Date(value.replace(" ", "T"));
  if (Number.isNaN(parsed.getTime())) return value;

  return parsed.toLocaleString("fr-FR", {
    day: "2-digit",
    month: "short",
    year: "numeric",
    hour: "2-digit",
    minute: "2-digit",
  });
}

export function formatSize(bytes: number): string {
  if (bytes < 1024) return `${bytes} o`;
  if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} Ko`;

  return `${(bytes / (1024 * 1024)).toFixed(1)} Mo`;
}
