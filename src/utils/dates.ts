// The builds API hands us dates in three shapes, and only one of them is
// unambiguous:
//
//   created_timestamp  1783410409                  epoch seconds, UTC
//   created            "2026-07-07T07:46:49"       no timezone designator
//   releaseDate        "2026-07-09T21:48:06.833Z"  explicit UTC
//
// ECMA-262 parses a date-*time* string with no offset as **local** time, while
// the backend means UTC — `created_timestamp` and `created` describe the same
// instant. Passing the bare string to `new Date()` therefore shifts every
// Edge/Windows date by the viewer's UTC offset, which silently moves builds
// across the 30/60-day rolling window and renders the wrong calendar day.
// Everything here funnels through `parseBuildDate` so that never happens again.

/** Date-time strings that already carry `Z` or a `±HH:MM` / `±HHMM` offset. */
const HAS_TIMEZONE = /(?:Z|[+-]\d{2}:?\d{2})$/i;

/** `YYYY-MM-DDTHH:MM(:SS(.sss)?)?` with no trailing offset. */
const NAKED_DATE_TIME = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?$/;

/**
 * Resolve any build date to epoch milliseconds, or `null` when it is absent or
 * unparseable. Numbers are epoch **seconds** (what UUP Dump emits); naked
 * date-time strings are pinned to UTC rather than the viewer's timezone.
 */
export function parseBuildDate(value?: string | number | null): number | null {
  if (value === null || value === undefined || value === '') return null;

  if (typeof value === 'number') {
    if (!Number.isFinite(value) || value <= 0) return null;
    return value * 1000;
  }

  const raw = value.trim();
  if (!raw) return null;

  // A bare `YYYY-MM-DD` is already UTC per spec; only the date-*time* form drifts.
  const normalized = NAKED_DATE_TIME.test(raw) && !HAS_TIMEZONE.test(raw) ? `${raw}Z` : raw;

  const parsed = Date.parse(normalized);
  return Number.isNaN(parsed) ? null : parsed;
}

/** Epoch millis for sorting. Unparseable dates sort last under `date-desc`. */
export function buildTimestamp(value?: string | number | null): number {
  return parseBuildDate(value) ?? 0;
}

const MONTHS_UTC = [
  'January', 'February', 'March', 'April', 'May', 'June',
  'July', 'August', 'September', 'October', 'November', 'December',
];

/**
 * Calendar month/year of an instant, read in UTC. The backend derives its own
 * `month`/`year` fields in UTC, so client-side month filtering has to agree
 * with it or the same build lands in different months on the two code paths.
 */
export function utcMonthName(epochMs: number): string {
  return MONTHS_UTC[new Date(epochMs).getUTCMonth()];
}

export function utcYear(epochMs: number): string {
  return String(new Date(epochMs).getUTCFullYear());
}

const FORMATTER_CACHE = new Map<string, Intl.DateTimeFormat>();

function getDateFormatter(options: Intl.DateTimeFormatOptions): Intl.DateTimeFormat {
  if (options === SHORT_DATE) return SHORT_DATE_FMT;
  if (options === LONG_DATE) return LONG_DATE_FMT;
  const key = JSON.stringify(options);
  let fmt = FORMATTER_CACHE.get(key);
  if (!fmt) {
    fmt = new Intl.DateTimeFormat('en-US', options);
    FORMATTER_CACHE.set(key, fmt);
  }
  return fmt;
}

/**
 * Render a build date. SHORT_DATE and LONG_DATE pin UTC: the timeline, the month
 * filter, the server-rendered list and the Patch Tuesday rule all use UTC days,
 * and a card in the viewer's timezone named a different day for the same release.
 */
export function formatBuildDate(
  value: string | number | null | undefined,
  options: Intl.DateTimeFormatOptions,
  fallback = 'Unknown',
): string {
  const epochMs = parseBuildDate(value);
  if (epochMs === null) return fallback;
  if (typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value)) {
    if (options === SHORT_DATE) return SHORT_DATE_FMT.format(epochMs);
    if (options === LONG_DATE) return LONG_CALENDAR_DATE_FMT.format(epochMs);
    const calendarOptions = { ...options, timeZone: 'UTC' };
    delete calendarOptions.hour;
    delete calendarOptions.minute;
    delete calendarOptions.timeZoneName;
    return getDateFormatter(calendarOptions).format(epochMs);
  }
  return getDateFormatter(options).format(epochMs);
}

export const SHORT_DATE: Intl.DateTimeFormatOptions = {
  year: 'numeric',
  month: 'short',
  day: 'numeric',
  timeZone: 'UTC',
};

export const LONG_DATE: Intl.DateTimeFormatOptions = {
  weekday: 'long',
  year: 'numeric',
  month: 'long',
  day: 'numeric',
  hour: '2-digit',
  minute: '2-digit',
  timeZone: 'UTC',
  timeZoneName: 'short',
};

const SHORT_DATE_FMT = new Intl.DateTimeFormat('en-US', SHORT_DATE);
const LONG_DATE_FMT = new Intl.DateTimeFormat('en-US', LONG_DATE);
const LONG_CALENDAR_DATE_FMT = new Intl.DateTimeFormat('en-US', {
  weekday: 'long',
  year: 'numeric',
  month: 'long',
  day: 'numeric',
  timeZone: 'UTC',
});
