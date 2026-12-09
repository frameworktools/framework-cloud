// Copies text, and says whether it did. Browsers without the clipboard API,
// or pages served without HTTPS, have none, and a denied write rejects.
export async function copyText(text) {
    try {
        if (!navigator.clipboard?.writeText) return false;
        await navigator.clipboard.writeText(text);
        return true;
    } catch {
        return false;
    }
}
