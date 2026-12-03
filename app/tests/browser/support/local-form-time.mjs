export function localFormTime(date, timeZone = 'Europe/Paris') {
    return new Intl.DateTimeFormat('sv-SE', {
        timeZone, year: 'numeric', month: '2-digit', day: '2-digit',
        hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
    }).format(date).replace(' ', 'T');
}
