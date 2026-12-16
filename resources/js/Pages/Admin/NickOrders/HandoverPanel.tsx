import { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import axios from 'axios';
import { Alert, Button, Card, Checkbox, Form, Input, Popconfirm, Space, Tag, message, theme } from 'antd';
import { INickOrder } from '@/InterFaces/nickOrder';

type Review = 'clear' | 'flagged' | 'unknown' | 'failed';
interface Delivery {
    account_password: string;
    account_password_confirmation: string;
    confirmed: boolean;
}

export function awaitingHandover(order: INickOrder) {
    return order.status !== 'refunded' && (order.handover_status === 'preparing' || order.handover_status === 'waiting_admin');
}

export function LoginCheck({ order }: { order: INickOrder }) {
    return order.check_status === 'captured'
        ? <Tag color="green">Đã đăng nhập khi chụp</Tag>
        : <Tag>Chưa kiểm tra</Tag>;
}

export function HandoverStatus({ order }: { order: INickOrder }) {
    if (order.status === 'refunded') return null;
    if (order.handover_status === 'waiting_admin') return <Tag color="red">Chờ admin xử lý</Tag>;
    if (order.handover_status === 'preparing') {
        if (order.auto_handover_phase === 'verify_change') return <Tag color="processing">Đang xác minh mật khẩu mới</Tag>;
        if (order.auto_handover_phase === 'ready_change') return <Tag color="processing">Đang chuẩn bị đổi mật khẩu</Tag>;
        if (order.inventory_review === 'clear') return <Tag color="blue">Chờ bàn giao</Tag>;
        if (order.recheck_at) return <Tag color="gold">Kiểm tra lại từ {new Date(order.recheck_at).toLocaleString('vi-VN')}</Tag>;
        return <Tag color="gold">Chờ kiểm tra kho sau mua</Tag>;
    }
    return null;
}

export function inventoryUpload(files: File[]) {
    const manifest = files.find(file => file.name === 'manifest.json');
    const snapshot = files.find(file => file.name === 'snapshot.json');
    if (files.length !== 2 || !manifest || !snapshot) {
        throw new Error('Chọn cùng lúc đúng hai tệp manifest.json và snapshot.json.');
    }
    if (files.some(file => file.size === 0 || file.size > 2 * 1024 * 1024)) {
        throw new Error('Mỗi tệp phải có dữ liệu và không vượt quá 2 MiB.');
    }
    const body = new FormData();
    body.append('manifest', manifest);
    body.append('snapshot', snapshot);
    return body;
}

function InventoryFiles({ order, saving, onSubmit }: {
    order: INickOrder; saving: boolean; onSubmit: (body: FormData) => Promise<void>;
}) {
    const input = useRef<HTMLInputElement>(null);
    const [upload, setUpload] = useState<FormData | null>(null);
    const [error, setError] = useState('');
    const select = (files: File[]) => {
        setError('');
        setUpload(null);
        if (!files.length) return;
        try {
            setUpload(inventoryUpload(files));
        } catch (err) {
            setError(err instanceof Error ? err.message : 'Chưa đọc được hai tệp kho.');
        }
    };
    return <div className="space-y-2 rounded-md border border-slate-200 p-3 dark:border-white/15">
        <div className="text-sm font-medium">Kiểm tra bằng tệp từ web_auto 1.9.4 trở lên</div>
        <p className="text-xs text-slate-600 dark:text-slate-300">
            Chọn cùng lúc <strong>manifest.json</strong> và <strong>snapshot.json</strong> của cùng lần chụp
            {' '}{order.recheck_at ? 'sau thời điểm kiểm tra lại' : 'sau khi khách mua'}. Mỗi tệp tối đa 2 MiB.
            {' '}Dữ liệu cả ba ngăn phải được đọc mới dù đã có ảnh chụp trước đó.
        </p>
        <input ref={input} type="file" multiple accept=".json" hidden disabled={saving}
            aria-label="Chọn manifest.json và snapshot.json"
            onChange={event => {
                select(Array.from(event.currentTarget.files ?? []));
                event.currentTarget.value = '';
            }} />
        <Space wrap size="small">
            <Button size="small" disabled={saving} onClick={() => input.current?.click()}>
                {upload ? 'Chọn lại' : 'Chọn 2 tệp JSON'}
            </Button>
            {upload && <>
                <span role="status" className="text-xs">Đã chọn 2 tệp</span>
                <Popconfirm title={`Gửi hai tệp kho để kiểm tra đơn #${order.id}?`}
                    description={`Tài khoản ${order.nick?.account_name || 'của đơn này'} · Chỉ gửi manifest.json và snapshot.json.`}
                    okText="Gửi kiểm tra" cancelText="Hủy" disabled={saving}
                    onConfirm={() => { setUpload(null); return onSubmit(upload); }}>
                    <Button type="primary" size="small" disabled={saving}>Kiểm tra kho</Button>
                </Popconfirm>
            </>}
        </Space>
        {error && <p role="alert" className="text-xs text-red-600 dark:text-red-400">{error}</p>}
    </div>;
}

function useWaitingUntil(recheckAt: string | null) {
    const deadline = recheckAt ? Date.parse(recheckAt) : 0;
    const [now, setNow] = useState(Date.now);
    useEffect(() => {
        if (deadline <= now || !Number.isFinite(deadline)) return;
        const timer = window.setTimeout(() => setNow(Date.now()), Math.max(0, deadline - Date.now()) + 100);
        return () => window.clearTimeout(timer);
    }, [deadline, now]);
    return deadline > now;
}

export default function HandoverPanel({ order }: { order: INickOrder }) {
    const { token } = theme.useToken();
    const [form] = Form.useForm<Delivery>();
    const [saving, setSaving] = useState(false);
    const waiting = useWaitingUntil(order.recheck_at);
    if (!awaitingHandover(order) || (!order.handover_reason && !order.can_manage_handover)) return null;
    const cleared = order.inventory_review === 'clear';
    const isEscalated = order.handover_status === 'waiting_admin';

    const submit = async (body: { review: Review } | Delivery | FormData) => {
        if (saving || waiting || !order.can_manage_handover) return;
        const action = body instanceof FormData ? 'inventory' : 'review' in body ? 'review' : 'complete';
        if (action === 'inventory' && cleared) return;
        setSaving(true);
        try {
            const { data } = await axios.post(`/admin/nick-orders/${order.id}/handover/${action}`, body, {
                headers: { Accept: 'application/json' },
            });
            if (data?.success !== true) throw new Error('Unexpected response');
            if (action === 'complete') form.resetFields();
            if (action === 'inventory') message.success(data.message || 'Đã nhận phản hồi kiểm tra kho.');
            else message.success(action === 'review' ? 'Đã ghi nhận kết quả kiểm tra.' : `Đã bàn giao đơn #${order.id}.`);
        } catch (error) {
            const data = axios.isAxiosError(error) ? error.response?.data : null;
            const detail = data?.errors && Object.values(data.errors).flat()[0];
            message.error(detail || data?.message || 'Chưa xác nhận được kết quả. Hãy kiểm tra lại trạng thái đơn.');
        } finally {
            router.reload({ only: ['orders'], onFinish: () => setSaving(false) });
        }
    };

    return <Card size="small" title={`Bàn giao đơn #${order.id}`}>
        <div className="space-y-3">
            {order.handover_reason && <Alert type={isEscalated ? 'warning' : 'info'} showIcon message={order.handover_reason} />}
            {order.can_manage_handover && <>
                {waiting ? <p className="text-sm">
                    Chờ đủ 15 phút rồi kiểm tra lại từ <strong>{new Date(order.recheck_at!).toLocaleString('vi-VN')}</strong>.
                </p> : cleared ? <Form form={form} layout="vertical" name={`handover-${order.id}`} disabled={saving} onFinish={submit}
                    className="auto-publish-fields" clearOnDestroy
                    style={{ '--credential-bg': token.colorBgContainer, '--credential-fg': token.colorText } as React.CSSProperties}>
                    <p className="mb-3 text-sm">Sau khi đổi mật khẩu game, nhập mật khẩu mới tại đây để giao cho khách.</p>
                    <div className="grid gap-x-4 sm:grid-cols-2">
                        <Form.Item label="Mật khẩu mới giao cho khách" name="account_password"
                            rules={[{ required: true, whitespace: true, message: 'Nhập mật khẩu mới.' }]}>
                            <Input.Password autoComplete="new-password" maxLength={64} />
                        </Form.Item>
                        <Form.Item label="Nhập lại mật khẩu" name="account_password_confirmation" dependencies={['account_password']}
                            rules={[{ required: true, message: 'Nhập lại mật khẩu mới.' },
                                ({ getFieldValue }) => ({ validator: async (_, value) => {
                                    if (value && value !== getFieldValue('account_password')) throw new Error('Mật khẩu không khớp.');
                                } })]}>
                            <Input.Password autoComplete="new-password" maxLength={64} />
                        </Form.Item>
                    </div>
                    <Form.Item name="confirmed" valuePropName="checked"
                        rules={[{ validator: async (_, value) => {
                            if (!value) throw new Error('Vui lòng xác nhận trước khi bàn giao.');
                        } }]}>
                        <Checkbox>Tôi đã đổi mật khẩu trong game cho tài khoản <strong>{order.nick?.account_name}</strong> và kiểm tra mật khẩu mới.</Checkbox>
                    </Form.Item>
                    <Button type="primary" htmlType="submit" loading={saving}>Bàn giao cho khách</Button>
                </Form> : <>
                    <InventoryFiles key={order.updated_at} order={order} saving={saving} onSubmit={submit} />
                    <p className="text-sm font-medium">Hoặc kiểm tra thủ công</p>
                    <p className="text-sm">
                        Kiểm tra đồ đang mặc, hành trang và rương <strong>ở thời điểm hiện tại</strong>.
                        Tính trang bị từ <strong>3 sao</strong>, kể cả Thần Linh.
                        Chỉ bỏ qua Hủy Diệt và Thiên Sứ.
                    </p>
                    <Space wrap>
                        <Popconfirm title="Đã kiểm tra đủ ba nơi và không còn đồ thuộc diện giữ lại?"
                            okText="Xác nhận" cancelText="Hủy" onConfirm={() => submit({ review: 'clear' })}>
                            <Button type="primary" disabled={saving}>Không còn đồ cần giữ</Button>
                        </Popconfirm>
                        <Popconfirm title={order.recheck_at || order.inventory_review === 'still_flagged' ? 'Vẫn còn đồ cần giữ sau khi kiểm tra lại?' : 'Xác nhận còn trang bị thuộc diện giữ lại?'}
                            description={order.recheck_at || order.inventory_review === 'still_flagged' ? 'Đơn sẽ chuyển sang chờ admin xử lý.' : 'Đơn sẽ chờ 15 phút trước khi kiểm tra lại.'}
                            okText="Xác nhận" cancelText="Hủy" onConfirm={() => submit({ review: 'flagged' })}>
                            <Button disabled={saving}>Còn đồ từ 3 sao</Button>
                        </Popconfirm>
                        <Button disabled={saving} onClick={() => submit({ review: 'unknown' })}>Chưa đủ dữ liệu</Button>
                    </Space>
                </>}
                {!waiting && !isEscalated && <div>
                    <Popconfirm title="Báo bàn giao thất bại và chuyển cho admin xử lý?" okText="Chuyển admin"
                        cancelText="Hủy" onConfirm={() => submit({ review: 'failed' })}>
                        <Button danger disabled={saving}>Chuyển admin xử lý</Button>
                    </Popconfirm>
                </div>}
            </>}
        </div>
    </Card>;
}
