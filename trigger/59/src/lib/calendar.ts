export const BUSINESS_TIME_ZONE = 'America/Sao_Paulo';

type CalendarDate = {
  year: number;
  month: number;
  day: number;
};

function partValue(parts: Intl.DateTimeFormatPart[], type: Intl.DateTimeFormatPartTypes): number {
  return Number(parts.find((part) => part.type === type)?.value);
}

export function calendarDate(now = new Date(), timeZone = BUSINESS_TIME_ZONE): CalendarDate {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).formatToParts(now);

  return {
    year: partValue(parts, 'year'),
    month: partValue(parts, 'month'),
    day: partValue(parts, 'day'),
  };
}

export function currentYear(now = new Date(), timeZone = BUSINESS_TIME_ZONE): number {
  return calendarDate(now, timeZone).year;
}

export function yearsSince(isoDate: string, now = new Date(), timeZone = BUSINESS_TIME_ZONE): number {
  const [foundedYear, foundedMonth, foundedDay] = isoDate.split('-').map(Number);
  const today = calendarDate(now, timeZone);
  let years = today.year - foundedYear;

  if (today.month < foundedMonth || (today.month === foundedMonth && today.day < foundedDay)) {
    years -= 1;
  }

  return Math.max(0, years);
}
