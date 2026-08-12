import { useState, useEffect, useCallback } from '@wordpress/element';
import { Button, Spinner, SelectControl } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { useLang } from '../i18n';

export default function LogsTab({ showNotice }) {
    const { t } = useLang();
    const [items, setItems] = useState([]);
    const [total, setTotal] = useState(0);
    const [page, setPage] = useState(1);
    const [pages, setPages] = useState(1);
    const [perPage, setPerPage] = useState(20);
    const [actionFilter, setActionFilter] = useState('');
    const [loading, setLoading] = useState(false);
    const [clearing, setClearing] = useState(false);
    const [expandedId, setExpandedId] = useState(null);
    const [selectedIds, setSelectedIds] = useState([]);
    const [batchLoading, setBatchLoading] = useState(false);
    const [jumpPage, setJumpPage] = useState('');

    // 'skip' covers the cases where an item left the queue without the AI ever running:
    // the comment was deleted, or a human (or another plugin) had already ruled on it.
    const ACTION_LABELS = {
        approve: { text: '✅ ' + t('logs.approved'), className: 'xcra-result-approved' },
        reject: { text: '🚫 ' + t('logs.rejected'), className: 'xcra-result-rejected' },
        flag: { text: '⚠️ ' + t('logs.flagged'), className: 'xcra-result-flagged' },
        skip: { text: '⏭️ ' + t('logs.skipped'), className: 'xcra-result-skipped' },
    };

    const fetchLogs = useCallback(async () => {
        setLoading(true);
        setSelectedIds([]);
        try {
            const params = new URLSearchParams({ page, per_page: perPage });
            // The injection view is a sentinel value in the same select rather than a
            // second control: it filters on a different column, but to the user it is
            // just one more way to narrow the list.
            if (actionFilter === '__injection__') {
                params.append('has_injection', '1');
            } else if (actionFilter) {
                params.append('action', actionFilter);
            }
            const res = await apiFetch({ path: `/xcra/v1/logs?${params}` });
            setItems(res.items || []);
            setTotal(res.total || 0);
            setPages(res.pages || 1);
        } catch (err) {
            console.error('Failed to fetch logs:', err);
        }
        setLoading(false);
    }, [page, perPage, actionFilter]);

    useEffect(() => { fetchLogs(); }, [fetchLogs]);

    const handleClearAll = async () => {
        if (!window.confirm(t('logs.clear_confirm'))) return;
        setClearing(true);
        try {
            await apiFetch({ path: '/xcra/v1/logs/clear', method: 'DELETE' });
            showNotice(t('logs.cleared'), 'success');
            setPage(1);
            fetchLogs();
        } catch (err) {
            showNotice(err.message || t('logs.clear_failed'), 'error');
        }
        setClearing(false);
    };

    // Send a comment back through moderation. The queue's retry works on a row that is
    // still queued; by the time a review reaches this screen that row is gone, so this
    // re-queues the comment itself and a second entry joins the first — the earlier
    // decision stays on record rather than being overwritten.
    const handleRecheck = async (id) => {
        try {
            await apiFetch({ path: `/xcra/v1/logs/recheck/${id}`, method: 'POST' });
            showNotice(t('logs.recheck_queued'));
        } catch (err) {
            const byCode = {
                gone: t('logs.recheck_gone'),
                spam: t('logs.recheck_spam'),
            };
            showNotice(byCode[err.code] || err.message || t('queue.operation_failed'), 'error');
        }
    };

    const handleBatchDelete = async () => {
        if (selectedIds.length === 0) return;
        if (!window.confirm(t('batch.confirm_delete'))) return;
        setBatchLoading(true);
        try {
            const res = await apiFetch({
                path: '/xcra/v1/logs/batch',
                method: 'DELETE',
                data: { ids: selectedIds },
            });
            showNotice(res.message);
            fetchLogs();
        } catch (err) {
            showNotice(err.message || t('batch.failed'), 'error');
        }
        setBatchLoading(false);
    };

    const toggleSelectAll = () => {
        if (selectedIds.length === items.length) {
            setSelectedIds([]);
        } else {
            setSelectedIds(items.map(i => i.id));
        }
    };

    const toggleSelectItem = (id) => {
        setSelectedIds(prev =>
            prev.includes(id) ? prev.filter(i => i !== id) : [...prev, id]
        );
    };

    const toggleExpand = (id) => {
        setExpandedId(prev => prev === id ? null : id);
    };

    const parseTokenUsage = (raw) => {
        if (!raw) return null;
        try { return typeof raw === 'string' ? JSON.parse(raw) : raw; }
        catch { return null; }
    };

    const handleJumpPage = () => {
        const p = parseInt(jumpPage, 10);
        if (p >= 1 && p <= pages) {
            setPage(p);
            setJumpPage('');
        }
    };

    return (
        <div className="xcra-logs-tab">
            <div className="xcra-queue-toolbar">
                <SelectControl
                    value={actionFilter}
                    options={[
                        { label: t('logs.all_actions'), value: '' },
                        { label: t('logs.approved'), value: 'approve' },
                        { label: t('logs.rejected'), value: 'reject' },
                        { label: t('logs.flagged'), value: 'flag' },
                        { label: t('logs.skipped'), value: 'skip' },
                        { label: t('logs.only_injection'), value: '__injection__' },
                    ]}
                    onChange={(val) => { setActionFilter(val); setPage(1); }}
                    __nextHasNoMarginBottom
                />
                <SelectControl
                    value={String(perPage)}
                    options={[
                        { label: '20 ' + t('queue.per_page'), value: '20' },
                        { label: '50 ' + t('queue.per_page'), value: '50' },
                        { label: '100 ' + t('queue.per_page'), value: '100' },
                    ]}
                    onChange={(val) => { setPerPage(Number(val)); setPage(1); }}
                    __nextHasNoMarginBottom
                />
                <span className="xcra-queue-count">{total} {t('queue.records')}</span>
                <Button variant="tertiary" onClick={fetchLogs} disabled={loading}>
                    {t('queue.refresh')}
                </Button>
                <Button
                    variant="secondary"
                    isDestructive
                    onClick={handleClearAll}
                    disabled={clearing || total === 0}
                    className="xcra-clear-logs-btn"
                >
                    {clearing && <Spinner />}
                    {t('logs.clear_all')}
                </Button>
            </div>

            {/* Batch action bar */}
            {selectedIds.length > 0 && (
                <div className="xcra-batch-bar">
                    <span className="xcra-batch-count">
                        {t('batch.selected').replace('%d', selectedIds.length)}
                    </span>
                    <Button
                        variant="secondary"
                        isDestructive
                        onClick={handleBatchDelete}
                        disabled={batchLoading}
                    >
                        {batchLoading && <Spinner />}
                        {t('batch.delete')}
                    </Button>
                </div>
            )}

            {loading ? (
                <div className="xcra-loading"><Spinner /></div>
            ) : items.length === 0 ? (
                <div className="xcra-empty">{t('logs.empty')}</div>
            ) : (
                <div className="xcra-table-wrap">
                <table className="xcra-table widefat striped">
                    <thead>
                        <tr>
                            <th className="xcra-col-check">
                                <input
                                    type="checkbox"
                                    checked={selectedIds.length === items.length && items.length > 0}
                                    onChange={toggleSelectAll}
                                />
                            </th>
                            <th>{t('logs.col_content')}</th>
                            <th>{t('queue.col_author')}</th>
                            <th>{t('queue.col_post')}</th>
                            <th>{t('queue.col_actions')}</th>
                            <th>{t('logs.col_reason')}</th>
                            <th>{t('logs.col_model')}</th>
                            <th>{t('queue.col_time')}</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        {items.map((item) => {
                            const isExpanded = expandedId === item.id;
                            const usage = parseTokenUsage(item.token_usage);
                            return (
                                <>
                                    <tr key={item.id} className={`${isExpanded ? 'xcra-row-expanded' : ''} ${selectedIds.includes(item.id) ? 'xcra-row-selected' : ''}`}>
                                        <td className="xcra-col-check">
                                            <input
                                                type="checkbox"
                                                checked={selectedIds.includes(item.id)}
                                                onChange={() => toggleSelectItem(item.id)}
                                            />
                                        </td>
                                        <td className="xcra-comment-cell">
                                            {item.comment_content
                                                ? item.comment_content.substring(0, 60) + (item.comment_content.length > 60 ? '...' : '')
                                                : <em>{t('queue.comment_deleted')}</em>
                                            }
                                        </td>
                                        <td>{item.comment_author || '—'}</td>
                                        <td>{item.post_title ? item.post_title.substring(0, 30) : '—'}</td>
                                        <td>
                                            <span className={ACTION_LABELS[item.action]?.className || ''}>
                                                {ACTION_LABELS[item.action]?.text || item.action}
                                            </span>
                                            {item.injection && (
                                                <span
                                                    className="xcra-injection-badge"
                                                    title={t('logs.injection_signals') + item.injection}
                                                >
                                                    🛡️ {t('logs.injection_short')}
                                                </span>
                                            )}
                                        </td>
                                        <td className="xcra-reason-cell" title={item.reason || ''}>
                                            {item.reason ? item.reason.substring(0, 50) + (item.reason.length > 50 ? '...' : '') : '—'}
                                        </td>
                                        <td>{item.ai_model || '—'}</td>
                                        <td className="xcra-time-cell">{item.created_at || '—'}</td>
                                        <td className="xcra-actions-cell">
                                            <Button variant="link" onClick={() => toggleExpand(item.id)}>
                                                {isExpanded ? t('logs.collapse') : t('logs.detail')}
                                            </Button>
                                            {/* No comment left to re-read, so nothing to re-review. */}
                                            {item.comment_content && (
                                                <Button variant="link" onClick={() => handleRecheck(item.id)}>
                                                    {t('logs.recheck')}
                                                </Button>
                                            )}
                                        </td>
                                    </tr>
                                    {isExpanded && (
                                        <tr key={`${item.id}-detail`} className="xcra-detail-row">
                                            <td colSpan={9}>
                                                <div className="xcra-detail-content">
                                                    <div className="xcra-detail-section">
                                                        <strong>{t('logs.full_content')}:</strong>
                                                        <p>{item.comment_content || '—'}</p>
                                                    </div>
                                                    <div className="xcra-detail-section">
                                                        <strong>{t('logs.full_reason')}:</strong>
                                                        <p>{item.reason || '—'}</p>
                                                    </div>
                                                    {item.injection && (
                                                        <div className="xcra-detail-section xcra-detail-injection">
                                                            <strong>🛡️ {t('logs.injection_detail')}:</strong>
                                                            <p><code>{item.injection}</code></p>
                                                        </div>
                                                    )}
                                                    <div className="xcra-detail-row-meta">
                                                        <span><strong>{t('logs.provider')}:</strong> {item.ai_provider || '—'}</span>
                                                        <span><strong>{t('logs.col_model')}:</strong> {item.ai_model || '—'}</span>
                                                        {usage && (
                                                            <span>
                                                                <strong>{t('logs.token_usage')}:</strong>{' '}
                                                                {usage.prompt_tokens || 0} + {usage.completion_tokens || 0} = {usage.total_tokens || 0}
                                                            </span>
                                                        )}
                                                    </div>
                                                </div>
                                            </td>
                                        </tr>
                                    )}
                                </>
                            );
                        })}
                    </tbody>
                </table>
                </div>
            )}

            {pages > 1 && (
                <div className="xcra-pagination">
                    <Button disabled={page <= 1} onClick={() => setPage(p => p - 1)}>
                        ‹ {t('queue.prev_page')}
                    </Button>
                    <span>{page} / {pages}</span>
                    <Button disabled={page >= pages} onClick={() => setPage(p => p + 1)}>
                        {t('queue.next_page')} ›
                    </Button>
                    <span className="xcra-page-jump">
                        <input
                            type="number"
                            min="1"
                            max={pages}
                            value={jumpPage}
                            onChange={(e) => setJumpPage(e.target.value)}
                            onKeyDown={(e) => e.key === 'Enter' && handleJumpPage()}
                            placeholder={t('queue.goto_page')}
                            className="xcra-page-input"
                        />
                        <Button variant="secondary" onClick={handleJumpPage} className="xcra-goto-btn">
                            GO
                        </Button>
                    </span>
                </div>
            )}
        </div>
    );
}
