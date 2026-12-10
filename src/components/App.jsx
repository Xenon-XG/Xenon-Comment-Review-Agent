import { useState, useCallback, useEffect } from '@wordpress/element';
import { TabPanel, Notice } from '@wordpress/components';
import SettingsTab from './SettingsTab';
import QueueTab from './QueueTab';
import LogsTab from './LogsTab';
import StatsTab from './StatsTab';
import AboutTab from './AboutTab';
import { LangProvider, useLang } from '../i18n';

const { settings: bootSettings, providers, defaultSystemPrompt, wpModerationEnabled, discussionSettingsUrl, version } = window.xcraData || {};

function AppInner() {
    const [globalNotice, setGlobalNotice] = useState(null);
    const [savedSettings, setSavedSettings] = useState(() => bootSettings || {});
    const [settings, setSettings] = useState(savedSettings);
    const [newApiKey, setNewApiKey] = useState('');
    const [saving, setSaving] = useState(false);
    const { lang, changeLang, langOptions, t } = useLang();

    const showNotice = useCallback((message, type = 'success') => {
        setGlobalNotice({ message, type });
    }, []);

    useEffect(() => {
        if (globalNotice?.type !== 'success') return;
        const timer = setTimeout(() => setGlobalNotice(null), 4000);
        return () => clearTimeout(timer);
    }, [globalNotice]);

    const tabs = [
        { name: 'settings', title: t('app.tabs.settings'), className: 'xcra-tab' },
        { name: 'queue', title: t('app.tabs.queue'), className: 'xcra-tab' },
        { name: 'logs', title: t('app.tabs.logs'), className: 'xcra-tab' },
        { name: 'stats', title: t('app.tabs.stats'), className: 'xcra-tab' },
        { name: 'about', title: t('app.tabs.about'), className: 'xcra-tab' },
    ];

    return (
        <div className="xcra-app">
            <div className="xcra-header">
                <h1 className="xcra-title">
                    <span className="xcra-logo">🤖</span>
                    {t('app.title')}
                    <span className="xcra-version">v{version}</span>
                </h1>
                <select
                    className="xcra-lang-select"
                    aria-label={t('app.language')}
                    value={lang}
                    onChange={(e) => changeLang(e.target.value)}
                >
                    {langOptions.map(opt => (
                        <option key={opt.value} value={opt.value}>{opt.label}</option>
                    ))}
                </select>
            </div>

            {!wpModerationEnabled && (
                <Notice status="warning" isDismissible={false} className="xcra-moderation-notice">
                    {t('app.moderation_warning')}
                    {' '}
                    <a href={discussionSettingsUrl}>
                        {t('app.moderation_link')}
                    </a>
                </Notice>
            )}

            {globalNotice && (
                <Notice
                    status={globalNotice.type}
                    isDismissible={true}
                    onDismiss={() => setGlobalNotice(null)}
                    className="xcra-global-notice"
                >
                    {globalNotice.message}
                </Notice>
            )}

            <TabPanel tabs={tabs} className="xcra-tab-panel">
                {(tab) => {
                    switch (tab.name) {
                        case 'settings':
                            return (
                                <SettingsTab
                                    settings={settings}
                                    setSettings={setSettings}
                                    newApiKey={newApiKey}
                                    setNewApiKey={setNewApiKey}
                                    saving={saving}
                                    setSaving={setSaving}
                                    dirty={Boolean(newApiKey) || Object.keys(settings).some(key => settings[key] !== savedSettings[key])}
                                    onSaved={setSavedSettings}
                                    providers={providers}
                                    defaultSystemPrompt={defaultSystemPrompt}
                                    showNotice={showNotice}
                                />
                            );
                        case 'queue':
                            return <QueueTab showNotice={showNotice} />;
                        case 'logs':
                            return <LogsTab showNotice={showNotice} />;
                        case 'stats':
                            return <StatsTab />;
                        case 'about':
                            return <AboutTab />;
                        default:
                            return null;
                    }
                }}
            </TabPanel>
        </div>
    );
}

export default function App() {
    return (
        <LangProvider>
            <AppInner />
        </LangProvider>
    );
}
