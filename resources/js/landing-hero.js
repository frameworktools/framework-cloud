// Hidden panels arrive as <template data-defer> (App\Support\DeferHidden). A panel's
// contents join the page the first time it is shown, so click handling is delegated.
// Widgets inside a deferred panel are set up when it is revealed (see onReveal).
const revealHooks = [];
const onReveal = hook => revealHooks.push(hook);
const reveal = el => {
    const template = el.querySelector(':scope > template[data-defer]');
    if (!template) return;
    template.replaceWith(template.content);
    revealHooks.forEach(hook => hook(el));
};
const setHidden = (el, hidden) => { if (!hidden) reveal(el); el.hidden = hidden; };
const onClick = (root, selector, handler) => root.addEventListener('click', event => {
    const target = event.target.closest(selector);
    if (target && root.contains(target)) handler(target, event);
});
const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
// The headline's last line: the opener, then the applied fields in a fresh random order, then the
// opener again. It pauses with the code examples' pause button, while hovered, and while unseen.
for (const root of document.querySelectorAll('[data-hero-words]')) {
    if (reducedMotion.matches) break;
    const words = [...root.querySelectorAll('[data-hero-word]')];
    const pass = () => [...words.keys()].slice(1).sort(() => Math.random() - 0.5);
    const place = (word, state) => {
        word.classList.toggle('opacity-0', state !== 'in');
        word.classList.toggle('translate-y-full', state === 'below');
        word.classList.toggle('-translate-y-full', state === 'above');
    };
    let current = 0, queue = [], paused = false, visible = true;
    document.addEventListener('landing-motion', event => { paused = event.detail.paused; });
    new IntersectionObserver(([entry]) => { visible = entry.isIntersecting; }).observe(root);
    reducedMotion.addEventListener('change', () => { if (reducedMotion.matches) paused = true; });
    setInterval(() => {
        if (paused || !visible || document.hidden || root.parentElement.matches(':hover')) return;
        if (!queue.length) queue = current === 0 ? pass() : [0];
        const next = queue.shift();
        place(words[current], 'above');
        // Start the incoming word below without a transition, then slide it up
        words[next].style.transition = 'none';
        place(words[next], 'below');
        words[next].offsetHeight;
        words[next].style.transition = '';
        place(words[next], 'in');
        current = next;
    }, 3500);
}

const background = document.querySelector('[data-bayes]');
if (background) import('./landing-demo').then(({ initBackground }) => initBackground(background));

for (const root of document.querySelectorAll('[data-landing-demo]')) {
    const slides = [...root.querySelectorAll('[data-demo-slide]')];
    const languageTabs = [...root.querySelectorAll('[data-demo-language]')];
    const panels = [...root.querySelectorAll('[data-demo-view-panel]')];
    const files = root.querySelector('[data-example-paths]');
    const paths = JSON.parse(files.dataset.examplePaths);
    const pause = root.querySelector('[data-demo-pause]');
    const status = root.querySelector('[data-demo-status]');
    const results = import('./landing-demo').then(({ initResults }) => initResults(root, setHidden));
    let current = 0, language = 'r', view = 'code';
    let stopped = reducedMotion.matches, visible = false, timer;

    function schedule() {
        clearTimeout(timer);
        if (stopped || !visible || document.hidden || root.matches(':hover') && !pause.matches(':focus')) return;
        timer = setTimeout(() => {
            if (view === 'code') show(current, 'results');
            else show(current + 1, 'code');
            if (!reducedMotion.matches) {
                panels.find(panel => !panel.hidden).animate({ opacity: [0, 1] }, { duration: 350, easing: 'ease-out' });
            }
        }, view === 'code' ? 5000 : 4000);
    }

    function show(index, nextView = view) {
        current = (index + slides.length) % slides.length;
        view = nextView;
        root.querySelectorAll('[data-demo-view]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.demoView === view)));
        panels.forEach(panel => setHidden(panel, panel.dataset.demoViewPanel !== view));
        slides.forEach((slide, i) => {
            setHidden(slide, i !== current);
            slide.querySelectorAll('[data-demo-code]').forEach(code => setHidden(code, code.dataset.demoCode !== language));
        });
        if (view === 'results') results.then(render => render(current, language));
        if (view === 'files') {
            const key = language === 'python' ? 'py' : language;
            files.querySelector('[data-project-editor]').dispatchEvent(new CustomEvent('project-example', {
                detail: { language: key, file: paths[key][current] },
            }));
        }
        root.querySelectorAll('[data-demo-select]').forEach(button => button.setAttribute('aria-pressed', String(Number(button.dataset.demoSelect) === current)));
        const title = slides[current].getAttribute('aria-label');
        root.querySelector('[data-demo-title]').textContent = title;
        status.textContent = `${title} example`;
        schedule();
    }

    function setStopped(value) {
        stopped = value;
        pause.setAttribute('aria-label', stopped ? 'Play examples' : 'Pause examples');
        pause.setAttribute('aria-pressed', String(stopped));
        status.setAttribute('aria-live', stopped ? 'polite' : 'off');
        schedule();
    }

    function setLanguage(tab) {
        language = tab.dataset.demoLanguage;
        root.querySelector('#demo-code').setAttribute('aria-labelledby', tab.id);
        languageTabs.forEach(other => {
            other.setAttribute('aria-selected', String(other === tab));
            other.tabIndex = other === tab ? 0 : -1;
        });
        show(current, 'code');
    }
    languageTabs.forEach((tab, index) => {
        tab.addEventListener('click', () => setLanguage(tab));
        tab.addEventListener('keydown', event => {
            if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
            event.preventDefault();
            const next = event.key === 'Home' ? 0 : event.key === 'End' ? languageTabs.length - 1 : (index + (event.key === 'ArrowRight' ? 1 : -1) + languageTabs.length) % languageTabs.length;
            setLanguage(languageTabs[next]);
            languageTabs[next].focus();
        });
    });
    const select = index => show(index);
    onClick(root, '[data-demo-view]', button => show(current, button.dataset.demoView));
    onClick(root, '[data-demo-select]', button => select(Number(button.dataset.demoSelect)));
    root.querySelector('[data-demo-previous]').addEventListener('click', () => select(current - 1));
    root.querySelector('[data-demo-next]').addEventListener('click', () => select(current + 1));
    pause.addEventListener('click', () => {
        setStopped(!stopped);
        document.dispatchEvent(new CustomEvent('landing-motion', { detail: { paused: stopped } }));
    });
    for (const event of ['pointerdown', 'focusin', 'click']) {
        root.addEventListener(event, e => {
            if (!pause.contains(e.target)) setStopped(true);
        });
    }
    root.addEventListener('pointerenter', () => clearTimeout(timer));
    root.addEventListener('pointerleave', schedule);
    document.addEventListener('visibilitychange', schedule);
    reducedMotion.addEventListener('change', () => { if (reducedMotion.matches) setStopped(true); });
    new IntersectionObserver(([entry]) => {
        visible = entry.intersectionRatio >= 0.5;
        schedule();
    }, { threshold: 0.5 }).observe(root);
    setStopped(stopped);
}
// Native details retain keyboard access and work without JavaScript.
for (const root of document.querySelectorAll('[data-setup-tabs]')) {
    const tabs = [...root.querySelectorAll('[data-setup-tab]')];
    const select = tab => {
        const key = tab.dataset.setupTab;
        tabs.forEach(other => { const active = other === tab; other.setAttribute('aria-selected', String(active)); other.tabIndex = active ? 0 : -1; });
        root.querySelectorAll('[data-setup-panel]').forEach(panel => { setHidden(panel, panel.dataset.setupPanel !== key); });
        root.querySelectorAll('[data-setup-path]').forEach(path => { setHidden(path, path.dataset.setupPath !== key); });
    };
    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => select(tab));
        tab.addEventListener('keydown', event => {
            if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
            event.preventDefault();
            const next = tabs[event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1 : (index + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length];
            select(next); next.focus();
        });
    });
}

// Best practices: a topic list, and a language choice that carries across topics
for (const root of document.querySelectorAll('[data-practices]')) {
    const tabs = [...root.querySelectorAll('[data-practice-tab]')];
    let language = 'r';
    const showLanguage = panel => {
        const codes = [...panel.querySelectorAll('[data-practice-code]')];
        const pick = codes.some(code => code.dataset.practiceCode === language) ? language : codes[0]?.dataset.practiceCode;
        codes.forEach(code => setHidden(code, code.dataset.practiceCode !== pick));
        panel.querySelectorAll('[data-practice-language]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.practiceLanguage === pick)));
    };
    // The heading's tagline slides up to the new topic's, or down when moving back up the list
    const taglines = [...root.querySelectorAll('[data-practice-word]')];
    let shown = tabs.findIndex(tab => tab.getAttribute('aria-selected') === 'true');
    const showTagline = index => {
        if (index === shown) return;
        const forward = index > shown;
        taglines.forEach((word, i) => {
            if (i !== shown && i !== index) return;
            if (i === index) {
                // Start the incoming tagline on the far side without a transition, then slide it in
                word.style.transition = 'none';
                word.classList.toggle('translate-y-full', forward);
                word.classList.toggle('-translate-y-full', !forward);
                word.offsetHeight;
                word.style.transition = '';
            }
            word.classList.toggle('opacity-0', i !== index);
            word.classList.toggle('translate-y-full', i !== index && !forward);
            word.classList.toggle('-translate-y-full', i !== index && forward);
        });
        shown = index;
    };
    const select = tab => {
        showTagline(tabs.indexOf(tab));
        tabs.forEach(other => { const active = other === tab; other.setAttribute('aria-selected', String(active)); other.tabIndex = active ? 0 : -1; });
        root.querySelectorAll('[data-practice-panel]').forEach(panel => {
            setHidden(panel, panel.dataset.practicePanel !== tab.dataset.practiceTab);
            if (panel.dataset.practicePanel === tab.dataset.practiceTab) showLanguage(panel);
        });
        root.querySelectorAll('[data-practice-dot]').forEach(dot => dot.setAttribute('aria-pressed', String(dot.dataset.practiceDot === tab.dataset.practiceTab)));
    };
    // Each topic has its own #practices-<topic> address, so links open it and Back returns to the last one.
    // Clicks add a history entry; arrow keys replace it.
    const hashFor = tab => `#practices-${tab.dataset.practiceTab}`;
    const go = (tab, mode = 'push') => {
        select(tab);
        if (location.hash !== hashFor(tab)) history[mode === 'push' ? 'pushState' : 'replaceState'](null, '', hashFor(tab));
    };
    const fromHash = () => { const tab = tabs.find(other => hashFor(other) === location.hash); if (tab) select(tab); return tab; };
    window.addEventListener('popstate', fromHash);
    window.addEventListener('hashchange', fromHash);
    if (fromHash()) root.scrollIntoView();
    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => go(tab));
        tab.addEventListener('keydown', event => {
            if (!['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
            event.preventDefault();
            const step = ['ArrowDown', 'ArrowRight'].includes(event.key) ? 1 : -1;
            const next = tabs[event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1 : (index + step + tabs.length) % tabs.length];
            go(next, 'replace'); next.focus();
        });
    });
    // Links from one topic to another select that topic's tab
    onClick(root, '[data-practice-goto]', button => {
        const tab = tabs.find(other => other.dataset.practiceTab === button.dataset.practiceGoto);
        go(tab); tab.focus();
    });
    // The strip under the panels steps through the topics, wrapping at either end
    onClick(root, '[data-practice-step]', button => {
        const current = tabs.findIndex(tab => tab.getAttribute('aria-selected') === 'true');
        go(tabs[(current + Number(button.dataset.practiceStep) + tabs.length) % tabs.length]);
    });
    onClick(root, '[data-practice-dot]', dot => go(tabs.find(tab => tab.dataset.practiceTab === dot.dataset.practiceDot)));
    onClick(root, '[data-practice-language]', button => {
        language = button.dataset.practiceLanguage;
        showLanguage(button.closest('[data-practice-panel]'));
    });
}

for (const menu of document.querySelectorAll('[data-site-menu]')) {
    menu.addEventListener('toggle', () => { if (menu.open) document.querySelectorAll('[data-site-menu]').forEach(other => { if (other !== menu) other.open = false; }); });
    menu.addEventListener('keydown', event => { if (event.key === 'Escape') { menu.open = false; menu.querySelector('summary').focus(); } });
    document.addEventListener('click', event => { if (!menu.contains(event.target)) menu.open = false; });
}

// Highlighted, escaped source is shared across examples instead of repeated in the page.
const projectSources = JSON.parse(document.querySelector('#landing-project-sources')?.textContent || '{}');
// Each example is a read-only project with language-specific files.
const initEditor = root => {
    if (root.dataset.editorReady) return;
    root.dataset.editorReady = 'true';
    let language = root.querySelector('[data-project-language]').dataset.projectLanguage;
    let file = 'main';
    const render = () => {
        const matchesVariant = panel => !root.dataset.projectVariant || panel.dataset.projectVariant === root.dataset.projectVariant;
        const available = [...root.querySelectorAll('[data-project-source]')].filter(panel => panel.dataset.projectSourceLanguage === language && matchesVariant(panel));
        if (!available.some(panel => panel.dataset.projectSource === file)) file = 'main';
        root.querySelectorAll('[data-project-source]').forEach(panel => {
            const active = panel.dataset.projectSourceLanguage === language && panel.dataset.projectSource === file && matchesVariant(panel);
            setHidden(panel, !active);
            if (active) {
                root.querySelector('[data-project-path]').textContent = panel.dataset.projectSourcePath;
                const terminal = root.querySelector('[data-project-terminal]');
                if (terminal) setHidden(terminal, !/console|^Terminal$/i.test(panel.dataset.projectSourcePath));
                const code = panel.querySelector('code');
                if (panel.dataset.projectContent && !code.childElementCount) code.innerHTML = projectSources[panel.dataset.projectContent] || '';
            }
        });
        root.querySelectorAll('[data-project-language]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.projectLanguage === language)));
        root.querySelectorAll('[data-project-files]').forEach(panel => { setHidden(panel, panel.dataset.projectFiles !== language || !matchesVariant(panel)); });
        root.querySelectorAll('[data-project-picker]').forEach(picker => {
            picker.hidden = picker.dataset.projectPicker !== language;
            if (!picker.hidden) picker.value = file;
        });
        root.querySelectorAll('[data-project-helper]').forEach(panel => { setHidden(panel, panel.dataset.projectHelper !== language || file !== (panel.dataset.projectHelperFor || 'main')); });
        root.querySelectorAll('[data-project-open]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.projectOpen === file)));
    };
    onClick(root, '[data-project-language]', button => { language = button.dataset.projectLanguage; render(); });
    onClick(root, '[data-project-open]', button => { file = button.dataset.projectOpen; render(); });
    root.querySelectorAll('[data-project-picker]').forEach(picker => picker.addEventListener('change', () => {
        file = picker.value;
        render();
    }));
    root.addEventListener('project-example', event => {
        ({ language, file } = event.detail);
        render();
        const tree = root.querySelector('[data-project-files]:not([hidden])');
        tree.querySelectorAll('details').forEach(folder => {
            folder.open = !!folder.querySelector('[data-project-open][aria-pressed="true"]');
        });
        tree.closest('aside').scrollTop = 0;
        root.querySelector('[data-project-source]:not([hidden])').scrollTop = 0;
    });
    root.addEventListener('project-variant', event => { root.dataset.projectVariant = event.detail; file = 'main'; render(); });
    render();
};
document.querySelectorAll('[data-project-editor]').forEach(initEditor);
onReveal(el => el.querySelectorAll('[data-project-editor]').forEach(initEditor));

for (const root of document.querySelectorAll('[data-structure-examples]')) {
    const buttons = [...root.querySelectorAll('[data-structure-select]')];
    const select = button => {
        const type = button.dataset.structureSelect;
        buttons.forEach(other => other.setAttribute('aria-pressed', String(other === button)));
        root.querySelectorAll('[data-structure-description]').forEach(panel => { setHidden(panel, panel.dataset.structureDescription !== type); });
        root.querySelectorAll('[data-project-editor]').forEach(editor => editor.dispatchEvent(new CustomEvent('project-variant', {detail: type})));
    };
    buttons.forEach((button, index) => {
        button.addEventListener('click', () => select(button));
        button.addEventListener('keydown', event => {
            if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
            event.preventDefault();
            const next = event.key === 'Home' ? 0 : event.key === 'End' ? buttons.length - 1 : (index + (event.key === 'ArrowRight' ? 1 : -1) + buttons.length) % buttons.length;
            select(buttons[next]); buttons[next].focus();
        });
    });
}

// Publishing demo: language tabs, and a Formatted / Raw output toggle for the model preview
for (const root of document.querySelectorAll('[data-publish-demo]')) {
    const tabs = [...root.querySelectorAll('[data-pd-tab]')];
    let language = tabs[0]?.dataset.pdTab, view = 'formatted';
    const render = () => {
        tabs.forEach(tab => { const active = tab.dataset.pdTab === language; tab.setAttribute('aria-selected', String(active)); tab.tabIndex = active ? 0 : -1; });
        root.querySelectorAll('[data-pd-view]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.pdView === view)));
        root.querySelectorAll('[data-pd-lang]').forEach(part => {
            setHidden(part, part.dataset.pdLang !== language || (part.dataset.pdPane !== undefined && part.dataset.pdPane !== view));
        });
    };
    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => { language = tab.dataset.pdTab; render(); });
        tab.addEventListener('keydown', event => {
            if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
            event.preventDefault();
            const next = tabs[event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1 : (index + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length];
            language = next.dataset.pdTab; render(); next.focus();
        });
    });
    onClick(root, '[data-pd-view]', button => { view = button.dataset.pdView; render(); });
}

for (const root of document.querySelectorAll('[data-cloud-screens]')) {
    const tabs = [...root.querySelectorAll('[data-cloud-tab]')];
    let pane = root.querySelector('[data-cloud-screen]:not([hidden])'), slide = 0, timer = null, visible = false, paused = false, stopped = reducedMotion.matches;
    // Fetch the screenshots for the current theme once the section is near, so switching shows no blank pane.
    new IntersectionObserver(entries => {
        visible = entries.some(entry => entry.isIntersecting);
        if (visible) {
            const theme = document.documentElement.classList.contains('dark') ? '-dark.' : '-light.';
            root.querySelectorAll('img[loading="lazy"]').forEach(img => { if (img.src.includes(theme)) img.loading = 'eager'; });
        }
        play();
    }, { rootMargin: '200px' }).observe(root);
    // The controls strip under the frame that belongs to the current pane
    const strip = () => root.querySelector(`[data-cloud-strip="${pane.dataset.cloudScreen}"]`);
    // Panes with several screenshots advance on their own while the section is in view.
    const show = index => {
        const slides = [...pane.querySelectorAll('[data-cloud-slide]')];
        slide = (index + slides.length) % slides.length;
        slides.forEach((el, i) => { setHidden(el, i !== slide); });
        pane.querySelectorAll('[data-cloud-caption]').forEach((el, i) => { setHidden(el, i !== slide); });
        strip().querySelectorAll('[data-cloud-dot]').forEach((dot, i) => dot.setAttribute('aria-pressed', String(i === slide)));
    };
    const play = () => {
        clearInterval(timer);
        timer = null;
        if (!visible || paused || stopped || pane.querySelectorAll('[data-cloud-slide]').length < 2) return;
        timer = setInterval(() => show(slide + 1), 5500);
    };
    const stage = pane.parentElement;
    stage.addEventListener('pointerenter', () => { paused = true; play(); });
    stage.addEventListener('pointerleave', () => { paused = false; play(); });
    onClick(root, '[data-cloud-dot]', dot => { show(Number(dot.dataset.cloudDot)); play(); });
    // Pause stops the slides until the reader presses Play; it applies to every pane.
    const label = () => root.querySelectorAll('[data-cloud-pause]').forEach(button => { button.setAttribute('aria-label', stopped ? 'Play screenshots' : 'Pause screenshots'); button.setAttribute('aria-pressed', String(stopped)); });
    onClick(root, '[data-cloud-pause]', () => { stopped = !stopped; label(); play(); });
    label();
    // The arrows step through a pane's screenshots, then on to the neighbouring feature
    onClick(root, '[data-cloud-step]', step => {
        const delta = Number(step.dataset.cloudStep), count = pane.querySelectorAll('[data-cloud-slide]').length, next = slide + delta;
        if (next >= 0 && next < count) { show(next); play(); return; }
        const index = tabs.findIndex(tab => tab.getAttribute('aria-selected') === 'true');
        select(tabs[(index + delta + tabs.length) % tabs.length]);
        if (delta < 0) { show(pane.querySelectorAll('[data-cloud-slide]').length - 1); play(); }
    });
    const select = tab => {
        tabs.forEach(other => {
            const active = other === tab;
            other.setAttribute('aria-selected', String(active));
            other.tabIndex = active ? 0 : -1;
            const screen = root.querySelector(`[data-cloud-screen="${other.dataset.cloudTab}"]`);
            setHidden(screen, !active);
            setHidden(root.querySelector(`[data-cloud-strip="${other.dataset.cloudTab}"]`), !active);
            if (active) pane = screen;
        });
        show(0);
        label();
        play();
    };
    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => select(tab));
        tab.addEventListener('keydown', event => {
            const step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[event.key];
            if (!step) return;
            event.preventDefault();
            const next = tabs[(index + step + tabs.length) % tabs.length];
            select(next);
            next.focus();
        });
    });
}

// Step 04: a tab per host. Each host plays its scenes in turn: the insert step in its editor,
// the link or image going in, and the published post. After the post, the next host's tab
// opens. Choosing a tab keeps that host looping instead. Panels and scenes share grid cells, so
// nothing changes height. The loop waits while the step is off screen or hovered, and stops
// for good when a step button is used or motion is reduced; the post stays shown then.
for (const root of document.querySelectorAll('[data-share-demo]')) {
    const tabs = [...root.querySelectorAll('[data-share-tab]')];
    const durations = [1800, 1800, 3200];
    let host = tabs[0].dataset.shareTab, scene = 2, playing = !reducedMotion.matches, rotating = true, visible = false, hovered = false, timers = [];
    const later = (fn, ms) => timers.push(setTimeout(fn, ms));
    const panel = () => root.querySelector(`[data-share-panel="${host}"]`);
    const play = element => {
        if (element.dataset.type !== undefined) {
            const text = element.dataset.type;
            element.textContent = '';
            [...text].forEach((_, i) => later(() => { element.textContent = text.slice(0, i + 1); }, 300 + i * 70));
        }
        // Links and code arrive whole, as a paste, with a moment's highlight
        if (element.dataset.paste !== undefined) {
            element.dataset.original ??= element.textContent;
            element.textContent = '';
            later(() => {
                element.textContent = element.dataset.original;
                element.classList.add('bg-sky-400/25');
                later(() => element.classList.remove('bg-sky-400/25'), 500);
            }, 250);
        }
        if (element.dataset.swap !== undefined) {
            element.dataset.original ??= element.textContent;
            element.textContent = element.dataset.original;
            later(() => { element.textContent = element.dataset.swap; }, 800);
        }
    };
    const show = index => {
        timers.forEach(clearTimeout); timers = [];
        scene = index;
        panel().querySelectorAll('[data-share-scene]').forEach(el => {
            const active = Number(el.dataset.shareScene) === index;
            el.classList.toggle('opacity-0', !active); el.classList.toggle('opacity-100', active);
            el.inert = !active;
            if (!active) return;
            el.querySelectorAll('[data-type], [data-paste], [data-swap]').forEach(play);
            // A scene taller than the frame scrolls down to its end after a moment
            el.querySelectorAll('[data-scroll]').forEach(page => {
                page.style.transition = 'none';
                page.style.transform = '';
                page.offsetHeight;
                // To the end of the page, or to put [data-scroll-to] near the top
                const target = page.querySelector('[data-scroll-to]');
                const end = () => {
                    const bottom = Math.max(0, page.scrollHeight - page.parentElement.clientHeight);
                    // A sticky header beside the page covers its top
                    const header = page.parentElement.querySelector(':scope > :not([data-scroll])');
                    const top = target ? target.offsetTop - (header?.offsetHeight ?? 0) - 8 : bottom;
                    return `translateY(-${Math.max(0, Math.min(bottom, top))}px)`;
                };
                if (reducedMotion.matches || !playing) { page.style.transform = end(); return; }
                later(() => { page.style.transition = 'transform 0.9s ease-in-out'; page.style.transform = end(); }, Number(page.dataset.scroll));
            });
            const reveal = el.querySelector('[data-reveal]');
            if (reveal) {
                reveal.classList.add('opacity-0');
                el.querySelector('[data-hide-on-reveal]').hidden = false;
                later(() => { reveal.classList.remove('opacity-0'); el.querySelector('[data-hide-on-reveal]').hidden = true; }, 800);
            }
        });
        root.querySelectorAll(`[data-share-host="${host}"] [data-share-step]`).forEach(step => step.setAttribute('aria-pressed', String(Number(step.dataset.shareStep) === index)));
        const timing = panel().dataset.shareDurations ? JSON.parse(panel().dataset.shareDurations) : durations;
        if (playing) later(advance, timing[index]);
    };
    const advance = () => {
        if (!playing) return;
        if (!visible || hovered || document.hidden) { later(advance, 600); return; }
        if (rotating && scene === durations.length - 1) {
            select(tabs[(tabs.findIndex(tab => tab.dataset.shareTab === host) + 1) % tabs.length]);
            return;
        }
        show((scene + 1) % durations.length);
    };
    const stop = () => { playing = false; };
    const select = tab => {
        host = tab.dataset.shareTab;
        tabs.forEach(other => { const active = other === tab; other.setAttribute('aria-selected', String(active)); other.tabIndex = active ? 0 : -1; });
        root.querySelectorAll('[data-share-panel]').forEach(el => {
            const active = el.dataset.sharePanel === host;
            el.classList.toggle('invisible', !active);
            el.inert = !active;
        });
        root.querySelectorAll('[data-share-host]').forEach(el => setHidden(el, el.dataset.shareHost !== host));
        show(playing ? 0 : 2);
    };
    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => { rotating = false; select(tab); });
        tab.addEventListener('keydown', event => {
            if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
            event.preventDefault();
            const next = tabs[event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1 : (index + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length];
            rotating = false; select(next); next.focus();
        });
    });
    onClick(root, '[data-share-step]', step => { stop(); show(Number(step.dataset.shareStep)); });
    root.querySelector('figure').addEventListener('mouseenter', () => { hovered = true; });
    root.querySelector('figure').addEventListener('mouseleave', () => { hovered = false; });
    reducedMotion.addEventListener('change', () => { if (reducedMotion.matches) { stop(); show(2); } });
    document.addEventListener('landing-motion', event => { if (event.detail.paused) { stop(); show(2); } });
    // The loop starts from the first scene once the step comes into view
    let started = false;
    new IntersectionObserver(([entry]) => {
        visible = entry.isIntersecting;
        if (visible && playing && !started) { started = true; show(0); }
    }, { threshold: 0.4 }).observe(root);
    show(2);
}
