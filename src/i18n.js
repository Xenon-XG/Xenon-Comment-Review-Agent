import { createContext, useContext, useState, useCallback, useEffect, useRef } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import locales from './locales';

const LangContext = createContext();
const localeKeys = Object.keys(locales);

const FALLBACK_LANG = 'en';

/** The language the backend has stored — it derives this from the WP locale. */
function getServerLang() {
    const saved = window.xcraData?.settings?.ui_language;
    return saved && locales[saved] ? saved : null;
}

/**
 * Push the active language to the backend so the AI writes its reasons in it.
 * Fire-and-forget: a failed sync only means the AI keeps the previous language.
 */
function syncLangToServer(lang) {
    apiFetch({
        path: '/xcra/v1/settings',
        method: 'POST',
        data: { ui_language: lang, ui_language_name: locales[lang].label },
    }).catch(() => { });
}

export function LangProvider({ children }) {
    const [lang, setLang] = useState(() => {
        // Per-browser choice wins, then whatever the backend resolved from the WP
        // locale. Hardcoding a default here would show one language on screen while
        // the AI answered in another.
        try {
            const saved = localStorage.getItem('xcra_lang');
            if (saved && locales[saved]) {
                return saved;
            }
        } catch {
            // localStorage unavailable (private mode / blocked) — fall through.
        }
        return getServerLang() || FALLBACK_LANG;
    });

    // If localStorage carried over a different choice than the backend has stored,
    // reconcile once on mount so the AI's language matches what's on screen.
    const synced = useRef(false);
    useEffect(() => {
        if (synced.current) {
            return;
        }
        synced.current = true;
        if (lang !== getServerLang()) {
            syncLangToServer(lang);
        }
    }, [lang]);

    const changeLang = useCallback((newLang) => {
        if (locales[newLang]) {
            setLang(newLang);
            try { localStorage.setItem('xcra_lang', newLang); } catch { }
            syncLangToServer(newLang);
        }
    }, []);

    const t = useCallback((key) => {
        const table = locales[lang]?.translations;
        return table?.[key] || key;
    }, [lang]);

    const langOptions = localeKeys.map(k => ({ value: k, label: locales[k].label }));

    return (
        <LangContext.Provider value={{ lang, changeLang, langOptions, t }}>
            {children}
        </LangContext.Provider>
    );
}

export function useLang() {
    return useContext(LangContext);
}
