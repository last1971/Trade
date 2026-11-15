// Только предварительная проверка формы; сервер повторяет правила под блокировкой.
export function divisionForm(values, available) {
    const errors = values.map(value => /^[1-9][0-9]*$/.test(String(value)) && Number.isSafeInteger(Number(value))
        ? '' : 'Введите целое положительное число');
    const total = values.reduce((sum, value, index) => sum + (errors[index] ? 0 : Number(value)), 0);
    const remaining = available - total;
    const error = !values.length ? 'Добавьте новую марку'
        : values.length > 500 ? 'За один раз — не больше 500 новых марок'
        : total > available - 1 ? 'На исходной марке должна остаться хотя бы 1 шт.' : '';
    return {errors, total, remaining, error, valid: !error && !errors.some(Boolean) && available > 1};
}

export function divisionRequestId() {
    // crypto.randomUUID недоступен на HTTP; getRandomValues доступен и там.
    const bytes = new Uint8Array(16);
    window.crypto.getRandomValues(bytes);
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    const hex = Array.from(bytes, value => value.toString(16).padStart(2, '0')).join('');
    return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
}
