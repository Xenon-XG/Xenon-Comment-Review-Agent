import { useCallback, useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';

export default function usePagedRecords(endpoint, page, setPage, perPage, filterKey, filterValue) {
    const [records, setRecords] = useState({ items: [], total: 0, pages: 1 });
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(null);
    const [revision, setRevision] = useState(0);
    const [selectedIds, setSelectedIds] = useState([]);
    const refresh = useCallback(() => setRevision(value => value + 1), []);

    useEffect(() => {
        let active = true;
        setLoading(true);
        setError(null);
        setSelectedIds([]);
        const params = new URLSearchParams({ page, per_page: perPage });
        if (filterValue) params.set(filterKey, filterValue);
        apiFetch({ path: `/xcra/v1/${endpoint}?${params}` }).then(result => {
            if (!active) return;
            const pages = Number(result.pages) || 1;
            if (page > pages) {
                setPage(pages);
                return;
            }
            setRecords({ items: result.items || [], total: Number(result.total) || 0, pages });
            setLoading(false);
        }).catch(err => {
            if (!active) return;
            setError(err?.message || '');
            setLoading(false);
        });
        return () => { active = false; };
    }, [endpoint, page, setPage, perPage, filterKey, filterValue, revision]);

    return { ...records, loading, error, refresh, selectedIds, setSelectedIds };
}
