// An autosaved page keeps its last change when a link leaves it. Inertia's
// visit would interrupt the save, and the page's timer dies with it, so the
// visit waits: any save in flight finishes, the pending change saves, and then
// the visit goes ahead. A failed save keeps you on the page with its errors.
//
// busy(): a save or publish is in flight. unsaved(): a change waits to autosave.
// save(): saves it now and resolves true when it saved.
export function saveBeforeLeaving(router, { busy, unsaved, save, wait = 100 }) {
    let target = null;
    let resuming = false;
    const settled = () => new Promise((resolve) => {
        const check = () => (busy() ? setTimeout(check, wait) : resolve());
        check();
    });
    const resume = async () => {
        await settled();
        // The user can keep typing while the request is in flight.
        while (unsaved()) {
            if (!await save()) {
                target = null;
                return;
            }
            await settled();
        }
        const visit = target;
        target = null;
        resuming = true;
        try {
            router.visit(visit.url.href ?? visit.url, {
                method: 'get',
                replace: visit.replace,
                preserveScroll: visit.preserveScroll,
                preserveState: visit.preserveState,
                only: visit.only,
                except: visit.except,
                headers: visit.headers,
            });
        } finally {
            resuming = false;
        }
    };

    return router.on('before', (event) => {
        const visit = event.detail.visit;
        // Saves themselves pass, as does the visit let go after saving
        if (resuming || visit.method !== 'get') return;
        // A second link while waiting replaces the first
        if (target) { target = visit; return false; }
        if (!busy() && !unsaved()) return;
        target = visit;
        resume();

        return false;
    });
}
