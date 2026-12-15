import axios from 'axios';
import { Button, Form, Input, Modal, Select } from 'antd';
import type { FormInstance } from 'antd';
import { base } from '../shared';
import type { LoginServer, Server } from '../types';

export default function AddAccountModal({
    open,
    form,
    servers,
    loginServers,
    busy,
    onClose,
    run,
}: {
    open: boolean;
    form: FormInstance;
    servers: Server[];
    loginServers: LoginServer[];
    busy: boolean;
    onClose: () => void;
    run: (action: () => Promise<unknown>, success?: string) => Promise<void>;
}) {
    const submit = (v: Record<string, unknown>) =>
        run(
            async () => {
                await axios.post(`${base}/accounts`, { ...v, usageType: 'warehouse' });
                onClose();
                form.resetFields();
            },
            'Đã thêm acc kho và xếp hàng lấy dữ liệu.',
        );

    return (
        <Modal
            width={640}
            rootClassName="nro-account-modal"
            title="Thêm acc kho"
            open={open}
            onCancel={onClose}
            footer={null}
            destroyOnHidden
        >
            <p className="mb-4 text-xs text-slate-500 dark:text-slate-400">
                Tool sẽ lấy dữ liệu game để bạn chọn vật phẩm đăng bán.
            </p>
            <Form form={form} layout="vertical" onFinish={submit}>
                <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-2">
                    <Form.Item
                        name="username"
                        label="Tài khoản game"
                        rules={[{ required: true, whitespace: true, message: 'Nhập tài khoản game.' }]}
                    >
                        <Input
                            prefix={<span className="text-slate-400">@</span>}
                            placeholder="Email hoặc tài khoản"
                            maxLength={141}
                            autoComplete="off"
                        />
                    </Form.Item>
                    <Form.Item
                        name="password"
                        label="Mật khẩu hiện tại"
                        rules={[{ required: true, message: 'Nhập mật khẩu game hiện tại.' }]}
                    >
                        <Input.Password placeholder="Mật khẩu đăng nhập game" maxLength={64} autoComplete="new-password" />
                    </Form.Item>
                    <Form.Item name="serverId" label="Server hiển thị" rules={[{ required: true }]}>
                        <Select
                            placeholder="Server trên shop"
                            options={servers.map(s => ({ value: s.id, label: s.name_view || s.name }))}
                        />
                    </Form.Item>
                    <Form.Item name="serverGameId" label="Server đăng nhập" rules={[{ required: true }]}>
                        <Select
                            placeholder="Server tool đăng nhập"
                            options={loginServers.map(s => ({ value: s.id, label: s.name }))}
                        />
                    </Form.Item>
                </div>
                <div className="flex justify-end gap-2 border-t border-slate-200 pt-3 dark:border-slate-700">
                    <Button onClick={onClose}>Hủy</Button>
                    <Button
                        type="primary"
                        htmlType="submit"
                        loading={busy}
                    >
                        Thêm acc kho
                    </Button>
                </div>
            </Form>
        </Modal>
    );
}
