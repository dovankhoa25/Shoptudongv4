import { useRef, useState } from 'react';
import axios from 'axios';
import { Alert, Button, Input, Modal, Table, Tag, message } from 'antd';

interface Row { nick_id: number; account_name?: string; source_job_id?: number; eligible: boolean; reason: string | null; }
interface Props { initialId?: number; onClose: () => void; onCreated: () => void | Promise<void>; }
export function parseRefreshNickIds(value: string): number[] {
    const tokens = value.trim().replace(/\s*-\s*/g, '-').split(/[\s,;]+/).filter(Boolean);
    const ids = new Set<number>();
    for (const token of tokens) {
        const match = /^#?(\d+)(?:-#?(\d+))?$/.exec(token);
        if (!match) throw new Error('Chỉ nhập ID tin hoặc khoảng ID, ví dụ 53639-53838.');
        const start = Number(match[1]), end = Number(match[2] || match[1]);
        if (!Number.isSafeInteger(start) || !Number.isSafeInteger(end) || start < 1 || end < start || end - start >= 200)
            throw new Error('Mỗi lượt tối đa 200 ID tin hợp lệ. Hãy chia khoảng ID lớn thành nhiều lượt.');
        for (let id = start; id <= end; id++) { ids.add(id); if (ids.size > 200) throw new Error('Mỗi lượt tối đa 200 ID tin.'); }
    }
    if (!ids.size) throw new Error('Nhập ID tin cần chụp lại.');
    return [...ids].sort((a, b) => a - b);
}

export default function AutoImageRefreshModal({ initialId, onClose, onCreated }: Props) {
    const [text, setText] = useState(initialId ? String(initialId) : '');
    const [rows, setRows] = useState<Row[] | null>(null);
    const [busy, setBusy] = useState<'preview' | 'create' | null>(null);
    const [error, setError] = useState('');
    const [locked, setLocked] = useState(false);
    const pending = useRef(false);
    const request = useRef<{ request_id: string; nick_ids: number[] } | null>(null);
    const eligible = rows?.filter(row => row.eligible).map(row => row.nick_id) || [];
    const problem = (failure: unknown) => axios.isAxiosError(failure)
        ? failure.response?.data?.message || 'Máy chủ chưa xác nhận yêu cầu. Vui lòng thử lại.'
        : failure instanceof Error ? failure.message : 'Chưa xử lý được yêu cầu.';
    const preview = async () => {
        if (pending.current || locked) return;
        setError(''); setRows(null);
        let ids: number[];
        try { ids = parseRefreshNickIds(text); } catch (failure) { setError(problem(failure)); return; }
        pending.current = true; setBusy('preview');
        try {
            const response = await axios.post('/admin/games/accounts/auto/refresh-images/preview', { nick_ids: ids });
            if (response.data?.success !== true || !Array.isArray(response.data?.data?.rows)) throw new Error('Chưa đọc được kết quả kiểm tra.');
            setRows(response.data.data.rows);
        } catch (failure) { setError(problem(failure)); }
        finally { pending.current = false; setBusy(null); }
    };
    const create = async () => {
        if (pending.current || !eligible.length) return;
        request.current ??= { request_id: crypto.randomUUID(), nick_ids: eligible };
        pending.current = true; setBusy('create'); setLocked(true); setError('');
        try {
            const response = await axios.post('/admin/games/accounts/auto/refresh-images', request.current, { timeout: 90000 });
            const data = response.data?.data;
            if (response.data?.success !== true || data?.count !== request.current.nick_ids.length || !Array.isArray(data.jobs)
                || data.jobs.length !== data.count || !data.jobs.every((job: { id?: number }) => Number.isInteger(job.id) && Number(job.id) > 0))
                throw new Error('Chưa xác nhận được kết quả. Dùng Gửi lại cùng yêu cầu để tránh xếp hàng trùng.');
            message.success(`Đã xếp hàng chụp lại ${data.count} tin. Tin cũ giữ nguyên ID.`);
            await onCreated(); onClose();
        } catch (failure) {
            setError(problem(failure));
            const status = axios.isAxiosError(failure) ? failure.response?.status : undefined;
            if (status && [400, 403, 409, 422].includes(status)) { setLocked(false); request.current = null; setRows(null); }
        } finally { pending.current = false; setBusy(null); }
    };
    return <Modal open title="Chụp lại ảnh tin đã đăng" width={720} maskClosable={!busy && !locked} keyboard={!busy && !locked}
        closable={!busy && !locked} onCancel={() => { if (!pending.current && !locked) onClose(); }} footer={<div className="flex flex-wrap justify-end gap-2">
            <Button disabled={!!busy || locked} onClick={onClose}>Đóng</Button>
            <Button disabled={!!busy || locked} loading={busy === 'preview'} onClick={() => void preview()}>Kiểm tra ID tin</Button>
            <Button type="primary" disabled={!eligible.length || (busy !== null && busy !== 'create')} loading={busy === 'create'} onClick={() => void create()}>
                {locked ? 'Gửi lại cùng yêu cầu' : `Chụp lại ${eligible.length || ''} tin hợp lệ`}
            </Button>
        </div>}>
        <div className="space-y-4">
            <Alert type="info" showIcon message="Chỉ cập nhật ảnh vào đúng tin cũ."
                description="Tool đăng nhập lại, kiểm tra đúng nhân vật rồi chụp bộ ảnh mới. ID, giá, mô tả và thông tin bán được giữ nguyên. Ảnh cũ chỉ được thay sau khi bộ ảnh mới hoàn tất." />
            <div><label htmlFor="refresh-nick-ids" className="mb-2 block text-sm font-medium">ID tin bán cần chụp lại</label>
                <Input.TextArea id="refresh-nick-ids" value={text} disabled={!!busy || locked} rows={3} maxLength={5000}
                    placeholder="Ví dụ: 53639-53838 hoặc 54347, 54345, 54344" onChange={event => { setText(event.target.value); setRows(null); request.current = null; }} />
                <p className="mt-1 text-xs text-slate-500 dark:text-slate-400">Tối đa 200 ID tin mỗi lượt; đây là ID tin bán, không phải ID job. Tin đã bán, đang có đơn hoặc thiếu dữ liệu đăng nhập sẽ bị bỏ qua trong bản kiểm tra.</p>
            </div>
            {error && <Alert type={locked ? 'warning' : 'error'} showIcon message={error} />}
            {locked && <Alert type="warning" showIcon message="Đang giữ nguyên yêu cầu. Nếu mất phản hồi, bấm Gửi lại cùng yêu cầu để kiểm tra và không tạo trùng." />}
            {rows && <Table<Row> size="small" rowKey="nick_id" dataSource={rows} pagination={rows.length > 10 ? { pageSize: 10, showSizeChanger: false } : false}
                columns={[{ title: 'Tin', dataIndex: 'nick_id', width: 85, render: id => `#${id}` },
                    { title: 'Tài khoản', dataIndex: 'account_name', render: value => <span className="break-all">{value || '—'}</span> },
                    { title: 'Kết quả', key: 'result', render: (_, row) => row.eligible ? <Tag color="success">Có thể chụp lại</Tag> : <span className="text-xs text-amber-700 dark:text-amber-400">{row.reason}</span> }]} />}
        </div>
    </Modal>;
}