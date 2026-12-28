export const DAY = 86_400_000;
const MANILA_OFFSET = 8 * 3_600_000;
export const dayOf = (at: number) => Math.floor((at + MANILA_OFFSET) / DAY) * DAY - MANILA_OFFSET;
export const fmt = (at: number, options: Intl.DateTimeFormatOptions) =>
    new Date(at).toLocaleString('en-US', { ...options, timeZone: 'Asia/Manila' });
export const clock = (at: number) => fmt(at, { hour: 'numeric', minute: '2-digit' });
export const shortDate = (at: number) => fmt(at, { month: 'short', day: 'numeric' });

export function relativeDate(at: number, now: number) {
    const days = (dayOf(at) - dayOf(now)) / DAY;
    if (days === 0) return 'Today';
    if (days === -1) return 'Yesterday';
    if (days === 1) return 'Tomorrow';
    return fmt(at, { weekday: 'short', month: 'short', day: 'numeric', ...(Math.abs(days) > 180 ? { year: 'numeric' } : {}) });
}
