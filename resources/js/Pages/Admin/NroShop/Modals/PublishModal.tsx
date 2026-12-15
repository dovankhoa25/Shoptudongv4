import axios from 'axios';
import { Package } from 'lucide-react';
import { Button, Form, Input, InputNumber, Modal, Select, Space, message } from 'antd';
import type { FormInstance } from 'antd';
import { base } from '../shared';
import type { Account, Inventory, Server } from '../types';

export default function PublishModal({
    open,
    account,
    selected,
    inventory,
    form,
    servers,
    busy,
    onBack,
    onDone,
    run,
}: {
    open: boolean;
    account: Account | null;
    selected: Record<number, number>;
    inventory: Inventory[];
    form: FormInstance;
    servers: Server[];
    busy: boolean;
    onBack: () => void;
    onDone: () => void;
    run: (action: () => Promise<unknown>, success?: string) => Promise<void>;
}) {
    const selectedRows = inventory.filter(row => selected[row.id]);
    const stackable = selectedRows.length > 0 && selectedRows.every(row => row.stackable);
    const maxPackages = selectedRows.length ? Math.min(...selectedRows.map(row => Math.floor(row.selectable / selected[row.id]))) : 1;
    const stockMode = Form.useWatch('stockMode', form) || 'fixed';
    const packageCount = Form.useWatch('packageCount', form) || 1;
    const defaultTitle = [...new Set(Object.keys(selected).map(id => inventory.find(row => row.id === Number(id))).filter((row): row is Inventory => !!row).map(row => row.item.name?.trim() || `Vật phẩm #${row.item.templateId}`))].join(', ').slice(0, 180);

    return (
        <Modal
            width={760}
            rootClassName="nro-account-modal"
            title="Đăng gói đồ"
            open={open}
            onCancel={onBack}
            footer={null}
        >
            {account && (
                <p className="mb-3">
                    Acc: <strong>{account.account_name}</strong> ·{' '}
                    {servers.find(s => s.id === account.server_id)?.name_view || 'Chưa cấu hình server'}
                </p>
            )}
            <Form
                form={form}
                layout="vertical"
                onFinish={v =>
                    run(async () => {
                        const { data } = await axios.post(`${base}/accounts/${account?.id}/listings`, {
                            ...v,
                            stockMode: stackable ? stockMode : 'fixed', packageCount: stackable && stockMode === 'fixed' ? packageCount : 1,
                            items: Object.entries(selected).map(([id, quantity]) => ({ id: Number(id), quantity })),
                        });
                        message.success(`Đã đăng mã #${data.id}`);
                        onDone();
                    })
                }
            >
                    <Form.Item name="title" label="Tên gói đồ (tùy chọn)" extra={defaultTitle ? `Để trống sẽ dùng: ${defaultTitle}` : 'Để trống để tự lấy tên vật phẩm.'}>
                        <Input prefix={<Package size={14} className="text-slate-400" aria-hidden="true" />} maxLength={180} placeholder={defaultTitle || 'Tên vật phẩm'} autoComplete="off" />
                    </Form.Item>
                <Form.Item
                    name="price"
                    label="Giá mỗi gói (đ)"
                    rules={[{ required: true }]}
                >
                    <InputNumber min={1} max={9999999999} className="w-full" />
                </Form.Item>
                <Form.Item name="costPrice" label="Giá nhập mỗi gói (đ)" extra="Tùy chọn. Chỉ chủ tin và admin có quyền xem; để trống nếu chưa biết giá nhập.">
                    <InputNumber min={0} max={9999999999} precision={0} className="!w-full" placeholder="Chưa nhập" />
                </Form.Item>
                <div className="mb-4 rounded-lg border border-slate-300 p-3 dark:border-slate-700">
                    {stackable ? <>
                        <Form.Item name="stockMode" label="Số gói mở bán" initialValue="fixed">
                            <Select options={[{ value: 'fixed', label: 'Cố định số gói' }, { value: 'auto', label: 'Tự động theo tồn kho' }]} />
                        </Form.Item>
                        {stockMode === 'fixed' && <Form.Item name="packageCount" label="Số gói đăng bán" initialValue={1} rules={[{ required: true }]}>
                            <InputNumber min={1} max={Math.max(1, maxPackages)} precision={0} className="!w-full" />
                        </Form.Item>}
                        <p className="text-xs text-slate-500">{stockMode === 'auto' ? `Hiện có thể bán ${maxPackages.toLocaleString('vi-VN')} gói. Tồn tự cập nhật sau mỗi lần lấy đủ dữ liệu kho.` : `Tối đa ${maxPackages.toLocaleString('vi-VN')} gói. Nhập thêm đồ không tự tăng số gói.`}</p>
                    </> : <p className="text-sm">Gói có trang bị: đăng một gói, mỗi trang bị một món.</p>}
                    <p className="mt-2 text-xs text-slate-500">Giá ở trên là giá mỗi gói; khách chọn số gói khi mua. Đồ giữ cho đơn khác đã được trừ.</p>
                </div>
                <Form.Item name="description" label="Mô tả công khai trên shop">
                    <Input.TextArea rows={3} />
                </Form.Item>
                <Space>
                    <Button onClick={onBack}>Quay lại dữ liệu</Button>
                    <Button
                        htmlType="submit"
                        type="primary"
                        loading={busy}
                    >
                        Đăng bán
                    </Button>
                </Space>
            </Form>
        </Modal>
    );
}
