import { useRef, useState } from 'react';
import axios from 'axios';
import { Alert, Button, Checkbox, Form, Input, InputNumber, Modal } from 'antd';
import { formatCurrency } from '@/Utils/currencyHelper';

export interface CarotReconciliation {
    state: 'none' | 'submitting' | 'ambiguous' | 'confirmed' | 'invalid';
    can_resolve: boolean;
    submitted_at: string | null;
    message: string | null;
}

export interface CarotResolutionOrder {
    id: number;
    transaction_code: string;
    account_name: string;
    server_name: string;
    amount: number;
    charge_amount: number;
    provider_topup_id: string | null;
    provider_balance_after: number | null;
    status: 'pending' | 'success' | 'failed' | 'cancelled';
    user: { username: string } | null;
    reconciliation?: CarotReconciliation;
}

export type CarotResolutionAction = 'complete' | 'refund';

interface ResolutionValues {
    message: string;
    provider_checked: boolean;
    provider_topup_id?: string;
    provider_balance_after?: number | null;
}

interface Props {
    order: CarotResolutionOrder;
    action: CarotResolutionAction;
    onClose: () => void;
    onResolved: () => void;
    onRefresh: () => void;
}

export default function CarotResolutionModal({ order, action, onClose, onResolved, onRefresh }: Props) {
    const [form] = Form.useForm<ResolutionValues>();
    const inFlight = useRef(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [needsRefresh, setNeedsRefresh] = useState(false);
    const refund = action === 'refund';
    const canResolve = order.status === 'pending' && order.reconciliation?.can_resolve === true;

    const submit = async (values: ResolutionValues) => {
        if (inFlight.current || needsRefresh || !canResolve) return;
        inFlight.current = true;
        setSaving(true);
        setError(null);
        try {
            const payload = {
                action,
                message: values.message.trim(),
                provider_checked: values.provider_checked === true,
                ...(!refund ? {
                    provider_topup_id: values.provider_topup_id?.trim() || null,
                    provider_balance_after: values.provider_balance_after ?? null,
                } : {}),
            };
            const response = await axios.post(`/admin/carot-recharges/${order.id}/resolve`, payload, { timeout: 90000 });
            const result = response.data?.data;
            const expectedStatus = refund ? 'failed' : 'success';
            if (response.data?.success !== true || Number(result?.id) !== order.id || result?.status !== expectedStatus) {
                setNeedsRefresh(true);
                setError('Chưa xác nhận được kết quả xử lý. Tải lại trạng thái đơn trước khi thao tác tiếp.');
                return;
            }
            onResolved();
        } catch (failure) {
            const status = axios.isAxiosError(failure) ? failure.response?.status : undefined;
            if (status && [400, 403, 409, 422].includes(status)) {
                const body = axios.isAxiosError(failure) ? failure.response?.data : null;
                const details = body?.errors && typeof body.errors === 'object'
                    ? Object.values(body.errors).flatMap(value => Array.isArray(value) ? value : [value]).filter(value => typeof value === 'string')
                    : [];
                setError(details.length ? details.join(' ') : body?.message || 'Chưa xử lý được đơn. Kiểm tra lại thông tin.');
                if (status === 403 || status === 409) setNeedsRefresh(true);
            } else {
                setNeedsRefresh(true);
                setError('Chưa xác nhận được kết quả từ máy chủ. Tải lại trạng thái đơn để tránh thao tác lặp.');
            }
        } finally {
            inFlight.current = false;
            setSaving(false);
        }
    };

    return <Modal open title={`${refund ? 'Hoàn tiền' : 'Xác nhận hoàn thành'} · Đơn #${order.id}`}
        width={560} onCancel={() => { if (!inFlight.current) onClose(); }}
        closable={!saving} maskClosable={!saving} keyboard={!saving}
        footer={<div className="flex flex-wrap justify-end gap-2">
            <Button disabled={saving} onClick={() => { if (!inFlight.current) onClose(); }}>Đóng</Button>
            {needsRefresh
                ? <Button type="primary" onClick={onRefresh}>Tải lại trạng thái</Button>
                : <Button type="primary" danger={refund} loading={saving} disabled={!canResolve} onClick={() => form.submit()}>
                    {refund ? `Xác nhận hoàn ${formatCurrency(order.charge_amount)}` : 'Xác nhận đã nạp thành công'}
                </Button>}
        </div>}>
        <div className="space-y-4">
            <dl className="grid grid-cols-1 gap-3 rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm dark:border-slate-700 dark:bg-slate-900 sm:grid-cols-2">
                <div className="min-w-0"><dt className="text-xs text-slate-500 dark:text-slate-400">Tài khoản nạp</dt><dd className="mt-1 break-all font-medium">{order.account_name}</dd></div>
                <div><dt className="text-xs text-slate-500 dark:text-slate-400">Server</dt><dd className="mt-1 font-medium">{order.server_name}</dd></div>
                <div><dt className="text-xs text-slate-500 dark:text-slate-400">Mệnh giá nạp</dt><dd className="mt-1 font-medium">{formatCurrency(order.amount)}</dd></div>
                <div><dt className="text-xs text-slate-500 dark:text-slate-400">Khách đã trả</dt><dd className="mt-1 font-semibold">{formatCurrency(order.charge_amount)}</dd></div>
            </dl>
            <Alert type={refund ? 'warning' : 'info'} showIcon
                message={refund ? `Hoàn ${formatCurrency(order.charge_amount)} vào ví của ${order.user?.username || 'khách mua'}.` : 'Ghi nhận lượt nạp đã được xác minh thành công.'}
                description={refund ? 'Hệ thống hoàn đúng số tiền khách đã trả và kết thúc đơn.' : 'Thao tác này cập nhật kết quả đơn, không gửi thêm lượt nạp.'} />
            {!canResolve && <Alert type="warning" showIcon message="Đơn hiện không đủ điều kiện xử lý. Hãy tải lại danh sách." />}
            {error && <Alert type={needsRefresh ? 'warning' : 'error'} showIcon message={error} />}
            <Form form={form} layout="vertical" onFinish={submit} disabled={saving || needsRefresh || !canResolve}
                initialValues={{ provider_checked: false, provider_topup_id: order.provider_topup_id || undefined, provider_balance_after: order.provider_balance_after }}>
                {!refund && <div className="grid grid-cols-1 gap-x-3 sm:grid-cols-2">
                    <Form.Item name="provider_topup_id" label="ID TOPUP (nếu có)"
                        rules={[{ pattern: /^\d+$/, message: 'ID TOPUP chỉ gồm chữ số.' }, { max: 191, message: 'ID TOPUP quá dài.' }]}>
                        <Input inputMode="numeric" autoComplete="off" maxLength={191} placeholder="ID từ lịch sử nạp" />
                    </Form.Item>
                    <Form.Item name="provider_balance_after" label="Số dư đại lý sau nạp (nếu có)"
                        rules={[{ type: 'number', min: 0, message: 'Số dư không được âm.' }]}>
                        <InputNumber<number> min={0} precision={2} addonAfter="đ" className="w-full" placeholder="Chưa có dữ liệu" />
                    </Form.Item>
                </div>}
                <Form.Item name="message" label="Ghi chú xử lý"
                    rules={[{ required: true, whitespace: true, message: 'Nhập kết quả kiểm tra trước khi xác nhận.' },
                        { validator: (_, value) => typeof value === 'string' && value.trim().length >= 5
                            ? Promise.resolve() : Promise.reject(new Error('Ghi chú cần ít nhất 5 ký tự.')) },
                        { max: 1000, message: 'Ghi chú tối đa 1.000 ký tự.' }]}>
                    <Input.TextArea rows={3} maxLength={1000} showCount placeholder={refund ? 'Kết quả kiểm tra và lý do hoàn tiền' : 'Kết quả kiểm tra lượt nạp thành công'} />
                </Form.Item>
                <Form.Item name="provider_checked" valuePropName="checked" className="mb-0"
                    rules={[{ validator: (_, value) => value === true ? Promise.resolve() : Promise.reject(new Error('Xác nhận đã kiểm tra kết quả nạp.')) }]}>
                    <Checkbox>{refund ? 'Tôi đã kiểm tra Bangiftcode và xác nhận có thể hoàn tiền đơn này.' : 'Tôi đã kiểm tra Bangiftcode và xác nhận tài khoản đã được nạp thành công.'}</Checkbox>
                </Form.Item>
            </Form>
        </div>
    </Modal>;
}