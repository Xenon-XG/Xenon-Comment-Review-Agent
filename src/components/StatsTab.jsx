import { useState, useEffect } from '@wordpress/element';
import { Card, CardBody, Spinner, Button } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { useLang } from '../i18n';

export default function StatsTab() {
    const { t } = useLang();
    const [stats, setStats] = useState(null);
    const [loading, setLoading] = useState(true);

    const fetchStats = async () => {
        setLoading(true);
        try {
            const res = await apiFetch({ path: '/xcra/v1/stats' });
            setStats(res);
        } catch (err) {
            console.error('Failed to fetch stats:', err);
        }
        setLoading(false);
    };

    useEffect(() => { fetchStats(); }, []);

    if (loading) return <div className="xcra-loading"><Spinner /></div>;
    if (!stats) return <div className="xcra-empty">{t('stats.load_failed')}</div>;

    const rate = (count) => stats.completed > 0 ? Math.round((count / stats.completed) * 100) : 0;

    return (
        <div className="xcra-stats-tab">
            <div className="xcra-stats-grid">
                <Card className="xcra-stat-card">
                    <CardBody>
                        <div className="xcra-stat-number">{stats.total}</div>
                        <div className="xcra-stat-label">{t('stats.total')}</div>
                    </CardBody>
                </Card>
                <Card className="xcra-stat-card xcra-stat-pending">
                    <CardBody>
                        <div className="xcra-stat-number">{stats.pending}</div>
                        <div className="xcra-stat-label">{t('stats.pending')}</div>
                    </CardBody>
                </Card>
                <Card className="xcra-stat-card xcra-stat-approved">
                    <CardBody>
                        <div className="xcra-stat-number">{stats.approved}</div>
                        <div className="xcra-stat-label">{t('stats.approved')}</div>
                        <div className="xcra-stat-rate">{rate(stats.approved)}%</div>
                    </CardBody>
                </Card>
                <Card className="xcra-stat-card xcra-stat-rejected">
                    <CardBody>
                        <div className="xcra-stat-number">{stats.rejected}</div>
                        <div className="xcra-stat-label">{t('stats.rejected')}</div>
                        <div className="xcra-stat-rate">{rate(stats.rejected)}%</div>
                    </CardBody>
                </Card>
                <Card className="xcra-stat-card xcra-stat-flagged">
                    <CardBody>
                        <div className="xcra-stat-number">{stats.flagged}</div>
                        <div className="xcra-stat-label">{t('stats.flagged')}</div>
                        <div className="xcra-stat-rate">{rate(stats.flagged)}%</div>
                    </CardBody>
                </Card>
                <Card className="xcra-stat-card xcra-stat-skipped">
                    <CardBody>
                        <div className="xcra-stat-number">{stats.skipped || 0}</div>
                        <div className="xcra-stat-label">{t('stats.skipped')}</div>
                    </CardBody>
                </Card>
                <Card className="xcra-stat-card xcra-stat-error">
                    <CardBody>
                        <div className="xcra-stat-number">{stats.error}</div>
                        <div className="xcra-stat-label">{t('stats.error')}</div>
                    </CardBody>
                </Card>
            </div>
            <div className="xcra-stats-refresh">
                <Button variant="tertiary" onClick={fetchStats} disabled={loading}>
                    {t('stats.refresh')}
                </Button>
            </div>
        </div>
    );
}
