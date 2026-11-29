const units = [[1e12, 'Bn'], [1e9, 'Md'], [1e6, 'M'], [1e3, 'k']];

function frenchNumberFormat(decimals) {
    return new Intl.NumberFormat('fr-FR', {
        minimumFractionDigits: decimals, maximumFractionDigits: decimals,
    });
}

const integerFormat = frenchNumberFormat(0);
const twoDecimalFormat = frenchNumberFormat(2);

export function exactNumber(value, decimals = 0) {
    let format = integerFormat;
    if (decimals === 2) format = twoDecimalFormat;
    else if (decimals !== 0) format = frenchNumberFormat(decimals);
    return format.format(Number(value)).replaceAll('\u202f', ' ').replaceAll('\u00a0', ' ');
}

export function compactNumber(value, decimals = 0) {
    if (Math.abs(value) < 10000) return exactNumber(value, decimals);
    const [divisor, suffix] = units.find(([divisor]) => Math.abs(value) >= divisor || Math.round(Math.abs(value) / (divisor / 1000) * 100) >= 100000);
    return exactNumber(value / divisor, 2) + ' ' + suffix;
}

export function displayQuantity(element, value, decimals = 0) {
    element.textContent = compactNumber(value, decimals);
    element.title = exactNumber(value, decimals);
    element.setAttribute('aria-label', element.title);
}
