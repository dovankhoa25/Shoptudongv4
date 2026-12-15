import { useCallback, useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { Alert, Button, Card, Checkbox, Empty, Form, Input, InputNumber, Modal, Pagination, Popconfirm, Select, Space, Table, Tag, message } from 'antd';
import { router } from '@inertiajs/react';

export const accountAutoBase = '/admin/games/accounts/auto';
export const captureLabels: Record<string, string> = {
    mid: 'Acc tầm trung', newborn: 'Acc sơ sinh', items: 'Bán đồ', event_items: 'Acc vật phẩm sự kiện',
};
export interface AutoCategory {
    id: number; name: string; capture_type: string;
}
export interface AutoConfig {
    categories: AutoCategory[];
    loginServers: { id: number; name: string; ip: string; port: number | string; server_id: number | null; display_server_name: string | null; available: boolean }[];
    servers: { id: number; name: string; name_view?: string }[];
}
interface AutoJob {
    id: number; account_name: string; category_id: number; categoryName?: string;
    price: number; description?: string | null; future_chest: boolean; status: string;
    error_code?: string | null; error_message?: string | null; progress_message?: string | null; message?: string | null;
    nick_id?: number | null; created_at?: string; updated_at?: string;
    server_game_id?: number | null; server_id?: number | null; server_index?: number | null;
}
interface AutoPage { data: AutoJob[]; current_page: number; total: number; per_page: number; last_page: number; }
interface Draft {
    account_name: string; account_password?: string; price: number; description?: string;
    category_id: number; server_game_id: number; future_chest?: boolean;
}
const emptyPage: AutoPage = { data: [], current_page: 1, total: 0, per_page: 20, last_page: 1 };
const activeStates = ['queued', 'processing', 'capturing', 'uploading'];
const editableStates = ['waiting_retry', 'rejected', 'failed'];
const statuses: Record<string, { label: string; color: string }> = {
    queued: { label: 'Chờ web_auto', color: 'default' },
    processing: { label: 'Đang xử lý', color: 'processing' },
    capturing: { label: 'Đang chụp ảnh', color: 'processing' },
    uploading: { label: 'Đang tải ảnh', color: 'processing' },
    waiting_retry: { label: 'Chờ đăng lại', color: 'warning' },
    rejected: { label: 'Cần sửa thông tin', color: 'error' },
    failed: { label: 'Đăng chưa hoàn tất', color: 'error' },
    published: { label: 'Đã đăng bán', color: 'success' },
    cancelled: { label: 'Đã hủy', color: 'default' },
};
const failures: Record<string, string> = {
    invalid_credentials: 'Sai tài khoản hoặc mật khẩu.',
    no_character: 'Tài khoản chưa có nhân vật trên server này.',
    network_exhausted: 'Đã thử hết proxy và IP máy nhưng chưa kết nối được.',
};
function errorText(error: unknown, fallback: string): string {
    if (!axios.isAxiosError(error)) return fallback;
    const details = error.response?.data?.errors;
    return details ? Object.values(details).flat().join(' ') : error.response?.data?.message || fallback;
}

function CaptureFields({ config, editing = false, disabled = false }: { config: AutoConfig; editing?: boolean; disabled?: boolean }) {
    const form = Form.useFormInstance();
    const categoryId = Form.useWatch('category_id', form);
    const category = config.categories.find(item => item.id === categoryId);
    const loginId = Form.useWatch('server_game_id', form);
    const loginServer = config.loginServers.find(item => item.id === loginId);
    const profile = category?.capture_type;
    useEffect(() => { if (category && profile !== 'mid') form.setFieldValue('future_chest', false); }, [category, profile, form]);
    return <>
        <div className="grid grid-cols-1 gap-x-4 md:grid-cols-2">
            <Form.Item name="account_name" label="Tài khoản game" rules={[{ required: true, whitespace: true, message: 'Nhập tài khoản game.' }]}>
                <Input autoComplete="off" maxLength={191} disabled={disabled} />
            </Form.Item>
            <Form.Item name="account_password" label={editing ? 'Mật khẩu mới (để trống nếu giữ nguyên)' : 'Mật khẩu game'}
                rules={editing ? [] : [{ required: true, message: 'Nhập mật khẩu game.' }]}>
                <Input.Password autoComplete="new-password" maxLength={64} disabled={disabled} />
            </Form.Item>
            <Form.Item name="category_id" label="Danh mục" rules={[{ required: true, message: 'Chọn danh mục đăng acc.' }]}>
                <Select showSearch optionFilterProp="label" disabled={disabled} placeholder="Chọn danh mục"
                    notFoundContent="Không có danh mục được phép đăng tự động"
                    options={config.categories.map(item => ({ value: item.id, label: '#' + item.id + ' · ' + item.name }))} />
            </Form.Item>
            <Form.Item name="server_game_id" label="Server đăng nhập game" rules={[{ required: true, message: 'Chọn server đăng nhập của acc.' }]}>
                <Select showSearch optionFilterProp="label" disabled={disabled} placeholder="Chọn server acc đang chơi"
                    options={config.loginServers.map(item => ({ value: item.id, disabled: !item.available,
                        label: item.name + ' → ' + (item.display_server_name || 'Chưa liên kết server hiển thị') + (item.available ? '' : ' · Chưa sẵn sàng') }))} />
            </Form.Item>
            <Form.Item name="price" label="Giá bán" rules={[{ required: true, type: 'number', min: 1, message: 'Nhập giá bán từ 1đ.' }]}>
                <InputNumber<number> className="w-full" min={1} max={9999999999} precision={0} addonAfter="đ" disabled={disabled}
                    formatter={value => `${value ?? ''}`.replace(/\B(?=(\d{3})+(?!\d))/g, '.')}
                    parser={value => Number((value || '').replace(/\./g, ''))} />
            </Form.Item>
        </div>
        <Form.Item name="description" label="Mô tả (có thể để trống)">
            <Input.TextArea rows={3} maxLength={10000} disabled={disabled} />
        </Form.Item>
        {category && <div className="mb-4 text-sm text-slate-600 dark:text-slate-300">
            Kiểu chụp: <strong>{captureLabels[profile || ''] || 'Chưa cấu hình'}</strong>
            {loginServer && <>{' · '}Hiển thị trên tin bán: <strong>{loginServer.display_server_name || 'Chưa liên kết'}</strong></>}
        </div>}
        <Form.Item name="future_chest" valuePropName="checked" className="mb-1">
            <Checkbox disabled={disabled || profile !== 'mid'}>Chụp thêm rương tương lai</Checkbox>
        </Form.Item>
        <p className="mb-4 text-xs text-slate-500">Chỉ áp dụng với acc tầm trung. web_auto chỉ đi tương lai khi nhiệm vụ từ #25 trở lên.</p>
    </>;
}

export default function AutoAccountPublish() {
    const [config, setConfig] = useState<AutoConfig>({ categories: [], loginServers: [], servers: [] });
    const [page, setPage] = useState<AutoPage>(emptyPage);
    const [form] = Form.useForm<Draft>();
    const [editForm] = Form.useForm<Draft>();
    const [loading, setLoading] = useState(true);
    const [busy, setBusy] = useState<string | number | null>(null);
    const [loadError, setLoadError] = useState('');
    const [configError, setConfigError] = useState('');
    const [editing, setEditing] = useState<AutoJob | null>(null);
    const [locked, setLocked] = useState(false);
    const request = useRef<(Draft & { request_id: string }) | null>(null);
    const controller = useRef<AbortController>();
    const currentPage = useRef(1);

    const refresh = useCallback(async (pageNumber = currentPage.current) => {
        controller.current?.abort();
        const next = new AbortController(); controller.current = next;
        try {
            const response = await axios.get(accountAutoBase, { params: { page: pageNumber }, signal: next.signal });
            const data = response.data.data;
            if (!Array.isArray(data?.data) || !Number.isInteger(data?.current_page)) throw new Error('Unexpected queue response');
            if (!next.signal.aborted) {
                setPage(data); currentPage.current = data.current_page; setLoadError('');
            }
        } catch (error) {
            if (!axios.isCancel(error)) setLoadError(errorText(error, 'Chưa tải được danh sách đăng tự động.'));
        }
    }, []);
    useEffect(() => {
        let mounted = true;
        const load = async () => {
            try {
                const response = await axios.get(`${accountAutoBase}/config`);
                const data = response.data.data;
                if (!Array.isArray(data?.categories) || !Array.isArray(data?.loginServers) || !Array.isArray(data?.servers)) throw new Error('Unexpected config response');
                if (mounted) setConfig(data);
            } catch (error) {
                if (mounted) setConfigError(errorText(error, 'Không tải được cấu hình đăng tự động. Tải lại trang để thử lại.'));
            } finally { if (mounted) setLoading(false); }
        };
        void load(); void refresh();
        return () => { mounted = false; controller.current?.abort(); request.current = null; };
    }, [refresh]);
    const hasActive = page.data.some(item => activeStates.includes(item.status));
    useEffect(() => {
        if (!hasActive || loadError) return;
        const timer = window.setInterval(() => { if (document.visibilityState === 'visible') void refresh(); }, 5000);
        return () => window.clearInterval(timer);
    }, [hasActive, loadError, refresh]);

    const submit = async (values: Draft) => {
        if (!request.current) request.current = { ...values, description: values.description || '', future_chest: !!values.future_chest, request_id: crypto.randomUUID() };
        setBusy('submit'); setLocked(true);
        try {
            const response = await axios.post(accountAutoBase, request.current);
            if (response.data?.success !== true) throw new Error('Queue request not acknowledged');
            request.current = null; setLocked(false); form.resetFields();
            message.success('Đã xếp hàng. Acc chỉ mở bán sau khi đăng nhập và tải đủ ảnh.');
            await refresh(1);
        } catch (error) {
            if (axios.isAxiosError(error) && [400, 403, 409, 422].includes(error.response?.status || 0)) {
                request.current = null; setLocked(false);
                message.error(errorText(error, 'Chưa lưu được yêu cầu đăng acc.'));
            } else {
                message.warning('Chưa xác nhận được kết quả. Kiểm tra danh sách hoặc bấm Gửi lại cùng yêu cầu để tránh tạo trùng.');
            }
        } finally { setBusy(null); }
    };
    const retry = async (item: AutoJob) => {
        setBusy(item.id);
        try { const response = await axios.post(`${accountAutoBase}/${item.id}/retry`); if (response.data?.success !== true) throw new Error('Retry not acknowledged'); message.success('Đã xếp hàng đăng lại.'); await refresh(); }
        catch (error) { message.error(errorText(error, 'Chưa thể đăng lại acc.')); }
        finally { setBusy(null); }
    };
    const startEdit = (item: AutoJob) => {
        setEditing(item);
        editForm.setFieldsValue({ account_name: item.account_name, account_password: '', category_id: item.category_id,
            server_game_id: item.server_game_id || undefined, price: Number(item.price), description: item.description || '', future_chest: item.future_chest });
    };
    const saveEdit = async (values: Draft) => {
        if (!editing) return;
        setBusy(editing.id);
        const payload = { ...values, description: values.description || '', future_chest: !!values.future_chest };
        if (!payload.account_password) delete payload.account_password;
        try { const response = await axios.patch(`${accountAutoBase}/${editing.id}`, payload); if (response.data?.success !== true) throw new Error('Update not acknowledged'); setEditing(null); editForm.resetFields(); message.success('Đã lưu. Bấm Đăng lại khi muốn chạy tiếp.'); await refresh(); }
        catch (error) { message.error(errorText(error, 'Chưa lưu được thông tin acc.')); }
        finally { setBusy(null); }
    };

    return <div className="space-y-5">
        <Alert type="info" showIcon message="web_auto tự đăng nhập, chụp ảnh và đăng bán theo danh mục."
            description="Chọn danh mục và server đăng nhập. Kiểu chụp và server hiển thị trên tin sẽ được chọn tự động. Hành tinh và cải trang lấy theo dữ liệu game." />
        <Card title="Thêm acc đăng tự động" loading={loading}>
            {configError && <Alert className="mb-4" type="warning" showIcon message={configError} />}
            <Form form={form} layout="vertical" initialValues={{ future_chest: false }} onFinish={submit}>
                <CaptureFields config={config} disabled={locked} />
                {locked && <Alert className="mb-4" type="warning" showIcon message="Đang giữ nguyên yêu cầu để kiểm tra kết quả, tránh đăng trùng." />}
                <Button type="primary" htmlType={locked ? 'button' : 'submit'} loading={busy === 'submit'} disabled={!!configError || (busy !== null && busy !== 'submit')}
                    onClick={locked ? () => request.current && void submit(request.current) : undefined}>
                    {locked ? 'Gửi lại cùng yêu cầu' : 'Xếp hàng đăng tự động'}
                </Button>
            </Form>
        </Card>
        <Card title="Theo dõi đăng acc tự động" extra={<Button disabled={busy !== null} onClick={() => void refresh()}>Làm mới</Button>}>
            {loadError && <Alert className="mb-4" type="warning" showIcon message={loadError} />}
            <Table<AutoJob> rowKey="id" dataSource={page.data} pagination={false} scroll={{ x: 900 }} locale={{ emptyText: <Empty description="Chưa có acc đăng tự động" /> }}
                columns={[
                    { title: 'Tài khoản', dataIndex: 'account_name', key: 'account', render: (value: string, item) => <><strong>{value}</strong><div className="text-xs text-slate-500">#{item.id}</div></> },
                    { title: 'Danh mục / Giá', key: 'category', render: (_, item) => <>{item.categoryName || config.categories.find(c => c.id === item.category_id)?.name || `#${item.category_id}`}<div>{Number(item.price).toLocaleString('vi-VN')}đ</div></> },
                    { title: 'Server', key: 'server', render: (_, item) => <>
                        <div>{config.loginServers.find(s => s.id === item.server_game_id)?.name || ('#' + item.server_game_id)}</div>
                        <div className="text-xs text-slate-500">Tin bán: {config.servers.find(s => s.id === item.server_id)?.name_view || config.servers.find(s => s.id === item.server_id)?.name || ('#' + item.server_id)}</div>
                    </> },
                    { title: 'Trạng thái', key: 'status', render: (_, item) => <><Tag color={statuses[item.status]?.color || 'default'}>{statuses[item.status]?.label || item.status}</Tag>
                        {item.future_chest && <div className="mt-1 text-xs text-slate-500">Có chọn rương tương lai</div>}
                        {(item.error_message || item.progress_message || item.message || item.error_code) && <div className="mt-2 max-w-sm text-sm text-slate-600 dark:text-slate-300">{item.error_message || failures[item.error_code || ''] || item.progress_message || item.message || item.error_code}</div>}
                        {item.status === 'rejected' && <div className="mt-1 text-xs text-red-600">Không hiển thị trên shop</div>}</> },
                    { title: 'Thao tác', key: 'actions', render: (_, item) => <Space wrap>
                        {editableStates.includes(item.status) && <>
                            <Button disabled={busy !== null} onClick={() => startEdit(item)}>Sửa thông tin</Button>
                            <Popconfirm title="Đăng lại acc này?" description="web_auto sẽ kiểm tra lại đăng nhập và chụp bộ ảnh mới." okText="Đăng lại" cancelText="Hủy" onConfirm={() => retry(item)}>
                                <Button loading={busy === item.id} disabled={busy !== null}>Đăng lại</Button>
                            </Popconfirm>
                        </>}
                        {item.status === 'published' && item.nick_id && <Button onClick={() => router.visit('/admin/games/accounts', { data: { search: item.nick_id } })}>Xem tin #{item.nick_id}</Button>}
                    </Space> },
                ]} />
            {page.total > page.per_page && <Pagination className="mt-4" current={page.current_page} pageSize={page.per_page} total={page.total} showSizeChanger={false} onChange={value => void refresh(value)} />}
        </Card>
        <Modal title="Sửa thông tin trước khi đăng lại" open={!!editing} destroyOnHidden onCancel={() => { setEditing(null); editForm.resetFields(); }}
            footer={null} width={680} maskClosable={busy === null}>
            <Form form={editForm} layout="vertical" onFinish={saveEdit}>
                <CaptureFields config={config} editing disabled={busy !== null} />
                <Space><Button onClick={() => { setEditing(null); editForm.resetFields(); }} disabled={busy !== null}>Hủy</Button><Button type="primary" htmlType="submit" loading={busy !== null}>Lưu thông tin</Button></Space>
            </Form>
        </Modal>
    </div>;
}
