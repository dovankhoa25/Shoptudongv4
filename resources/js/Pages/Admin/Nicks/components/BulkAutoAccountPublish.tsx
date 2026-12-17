import { useRef, useState } from 'react';
import axios from 'axios';
import { Alert, Button, Checkbox, Form, Grid, Input, InputNumber, Select, Space, Table, Tag, message, theme } from 'antd';
import type { AutoConfig } from './AutoAccountPublish';

type BulkFormat = 'full' | 'account_server_password_price' | 'account_server_password'
    | 'account_password_server_price' | 'account_password_server';
interface BulkDraft {
    text: string;
    format: BulkFormat;
    default_price?: number | null;
    default_category_id?: number;
    future_chest?: boolean;
}
interface PreviewRow {
    line: number; account_name: string; server_game_id: number; server_name: string;
    category_id: number; category_name: string; price: number; description: string;
    password_code: string | null;
}
interface BulkPayload extends BulkDraft { request_id: string; }
interface InputError { field: string; line?: number; text: string; }
const formats: { value: BulkFormat; label: string; example: string }[] = [
    { value: 'full', label: 'TK | MK | SV | Danh mục | Giá | Mô tả', example: 'khoa@ss.ss|matkhau|2|2|15000|Acc sơ sinh' },
    { value: 'account_server_password_price', label: 'TK | SV | MK | Giá', example: 'khoa@ss.ss|2|matkhau|15000' },
    { value: 'account_server_password', label: 'TK | SV | MK', example: 'khoa@ss.ss|2|matkhau' },
    { value: 'account_password_server_price', label: 'TK | MK | SV | Giá', example: 'khoa@ss.ss|matkhau|2|15000' },
    { value: 'account_password_server', label: 'TK | MK | SV', example: 'khoa@ss.ss|matkhau|2' },
];
function errorsFrom(error: unknown, fallback: string): InputError[] {
    if (!axios.isAxiosError(error)) return [{ field: 'request', text: fallback }];
    const errors = error.response?.data?.errors;
    if (!errors || typeof errors !== 'object') return [{ field: 'request', text: error.response?.data?.message || fallback }];
    const details = Object.entries(errors).flatMap(([field, value]) => {
        const match = /^rows\.(\d+)\./.exec(field);
        return (Array.isArray(value) ? value : [value]).filter(item => typeof item === 'string')
            .map(text => ({ field, line: match ? Number(match[1]) : undefined, text: String(text) }));
    });
    return details.length ? details : [{ field: 'request', text: fallback }];
}
export default function BulkAutoAccountPublish({ config, base, disabled, onBusyChange, onLockChange, onCreated }: {
    config: AutoConfig; base: string; disabled: boolean;
    onBusyChange: (busy: boolean) => void; onLockChange: (locked: boolean) => void;
    onCreated: () => void | Promise<void>;
}) {
    const { token } = theme.useToken();
    const compact = !Grid.useBreakpoint().md;
    const [form] = Form.useForm<BulkDraft>();
    const format = (Form.useWatch('format', form) || 'full') as BulkFormat;
    const text = Form.useWatch('text', form) || '';
    const [rows, setRows] = useState<PreviewRow[] | null>(null);
    const [errors, setErrors] = useState<InputError[]>([]);
    const [busy, setBusy] = useState<'preview' | 'submit' | null>(null);
    const [locked, setLocked] = useState(false);
    const action = useRef(false);
    const request = useRef<BulkPayload | null>(null);
    const currentFormat = formats.find(item => item.value === format)!;
    const count = text.split(/\r\n|\r|\n/).filter((line: string) => line.trim() !== '').length;
    const readOnly = disabled || busy !== null || locked;
    const setRequestLock = (value: boolean) => { setLocked(value); onLockChange(value); };
    const setAction = (value: 'preview' | 'submit' | null) => { setBusy(value); onBusyChange(value !== null); };
    const invalidate = () => { setRows(null); setErrors([]); request.current = null; };
    const preview = async (values: BulkDraft) => {
        if (action.current || locked || disabled) return;
        action.current = true; setAction('preview'); setErrors([]); setRows(null);
        try {
            const response = await axios.post(base + '/bulk/preview', { ...values, future_chest: !!values.future_chest });
            const data = response.data?.data;
            if (response.data?.success !== true || !Array.isArray(data?.rows) || data.count !== data.rows.length || data.count < 1)
                throw new Error('Unexpected preview response');
            setRows(data.rows);
        } catch (error) {
            setErrors(errorsFrom(error, 'Chưa kiểm tra được danh sách. Bấm Kiểm tra danh sách để thử lại.'));
        } finally { action.current = false; setAction(null); }
    };
    const submit = async () => {
        if (action.current || disabled || !rows?.length) return;
        action.current = true;
        if (!request.current) request.current = { ...form.getFieldsValue(), future_chest: !!form.getFieldValue('future_chest'), request_id: crypto.randomUUID() };
        setRequestLock(true); setAction('submit'); setErrors([]);
        let created = false;
        try {
            const response = await axios.post(base + '/bulk', request.current);
            const result = response.data?.data;
            if (response.data?.success !== true || result?.count !== rows.length || !Array.isArray(result.jobs)
                || result.jobs.length !== rows.length || !result.jobs.every((job: { id?: number }) => Number.isInteger(job.id) && Number(job.id) > 0))
                throw new Error('Bulk request not acknowledged');
            const total = response.data.data.count;
            request.current = null; setRequestLock(false); setRows(null); form.resetFields();
            message.success('Đã xếp hàng ' + total.toLocaleString('vi-VN') + ' tài khoản.');
            created = true;
        } catch (error) {
            if (axios.isAxiosError(error) && [400, 403, 409, 422].includes(error.response?.status || 0)) {
                request.current = null; setRequestLock(false); setRows(null);
                setErrors(errorsFrom(error, 'Chưa xếp hàng được danh sách. Kiểm tra lại dữ liệu.'));
            } else {
                message.warning('Chưa xác nhận được kết quả. Danh sách đang được giữ để gửi lại cùng yêu cầu.');
            }
        } finally { action.current = false; setAction(null); }
        if (created) void Promise.resolve(onCreated()).catch(() => message.warning('Đã xếp hàng. Bấm Làm mới ở danh sách theo dõi để xem kết quả.'));
    };
    const account = (row: PreviewRow) => <div className="min-w-0">
        <strong className="break-all">{row.account_name}</strong>
        {row.password_code && <Tag className="ml-1" color="purple">{row.password_code}</Tag>}
    </div>;
    const rowDescription = (row: PreviewRow) => row.description
        ? <span className="line-clamp-2 break-words" title={row.description}>{row.description}</span>
        : <span className="text-slate-500 dark:text-slate-400">Trống</span>;
    return <div className="space-y-4">
        <Form form={form} name="autoAccountBulk" layout="vertical" disabled={readOnly}
            initialValues={{ format: 'full', future_chest: false }} onFinish={preview} onValuesChange={invalidate}
            className="auto-publish-fields"
            style={{ '--credential-bg': token.colorBgContainer, '--credential-fg': token.colorText } as React.CSSProperties}>
            <div className="grid grid-cols-1 gap-x-4 lg:grid-cols-3">
                <Form.Item name="format" label="Định dạng mỗi dòng" className="lg:col-span-3">
                    <Select options={formats.map(({ value, label }) => ({ value, label }))} />
                </Form.Item>
                <Form.Item name="default_category_id" label={format === 'full' ? 'Danh mục chung (không dùng với định dạng đầy đủ)' : 'Danh mục chung'}
                    dependencies={['format']} rules={[{ required: format !== 'full', message: 'Chọn danh mục chung.' }]}
                    className="lg:col-span-2">
                    <Select showSearch allowClear optionFilterProp="label" placeholder="Chọn danh mục"
                        disabled={readOnly || format === 'full'}
                        notFoundContent="Không có danh mục được phép đăng tự động"
                        options={config.categories.map(item => ({ value: item.id, label: '#' + item.id + ' · ' + item.name }))} />
                </Form.Item>
                <Form.Item name="default_price" label="Giá chung cho dòng thiếu giá"
                    rules={[{ type: 'number', min: 1, max: 9999999999, message: 'Giá chung phải từ 1đ đến 9.999.999.999đ.' }]}>
                    <InputNumber<number> className="w-full" min={1} max={9999999999} precision={0} addonAfter="đ" placeholder="Nhập khi cần"
                        formatter={value => String(value ?? '').replace(/\B(?=(\d{3})+(?!\d))/g, '.')}
                        parser={value => Number((value || '').replace(/\./g, ''))} />
                </Form.Item>
            </div>
            <Form.Item name="text" label="Danh sách tài khoản"
                rules={[{ required: true, whitespace: true, message: 'Nhập danh sách tài khoản.' }, { max: 2200000, message: 'Danh sách quá dài. Hãy chia thành nhiều lượt.' }]}
                extra={<span className="text-xs">Mỗi dòng một tài khoản, tối đa 200 dòng có dữ liệu. Đang nhập: {count.toLocaleString('vi-VN')}.</span>}>
                <Input.TextArea autoSize={{ minRows: 6, maxRows: 14 }} autoComplete="off" spellCheck={false}
                    className="font-mono text-sm" placeholder={currentFormat.example} />
            </Form.Item>
            <div className="mb-3 space-y-1 text-xs text-slate-600 dark:text-slate-300">
                <p>Ví dụ: <code className="break-all">{currentFormat.example}</code></p>
                <p>SV là ID trong bảng server đăng nhập game, không phải ID server hiển thị trên tin bán. Giá ghi bằng số nguyên, ví dụ 15000.</p>
                {format === 'full'
                    ? <p>Có thể bỏ mô tả. Dòng chỉ có TK | MK | SV | Danh mục dùng giá chung; cột thứ năm là chữ sẽ được hiểu là mô tả và dùng giá chung.</p>
                    : <p>Danh mục lấy từ lựa chọn chung. {format.endsWith('_price') ? 'Dòng không có giá riêng hoặc để trống giá sẽ dùng giá chung.' : 'Các dòng dùng giá chung.'}</p>}
                <p>Mã null–null5 dùng cấu hình mật khẩu của chính bạn và vẫn cần quyền sử dụng mã; chỉ áp dụng danh mục #1.</p>
            </div>
            <details className="mb-4 rounded-lg border border-slate-200 px-3 py-2 text-xs dark:border-white/15">
                <summary className="cursor-pointer font-medium">Tra ID server và danh mục</summary>
                <div className="mt-2 grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div><strong>Server đăng nhập</strong><ul className="mt-1 space-y-1">
                        {config.loginServers.map(server => <li key={server.id}>#{server.id} · {server.name}
                            {server.display_server_name && ' → ' + server.display_server_name}
                            {!server.available && <span className="text-amber-600 dark:text-amber-400"> · Chưa sẵn sàng</span>}</li>)}
                    </ul></div>
                    <div><strong>Danh mục được phép đăng</strong><ul className="mt-1 space-y-1">
                        {config.categories.map(category => <li key={category.id}>#{category.id} · {category.name}</li>)}
                    </ul></div>
                </div>
            </details>
            <Form.Item name="future_chest" valuePropName="checked" className="mb-1">
                <Checkbox>Chụp thêm rương tương lai cho các dòng thuộc danh mục #1</Checkbox>
            </Form.Item>
            <p className="mb-3 text-xs text-slate-600 dark:text-slate-300">
                Từ nhiệm vụ #25, tool dùng 1 ngọc xanh hoặc hồng để tăng tốc, kể cả viên cuối. Hết ngọc sẽ chờ miễn phí. Các danh mục khác bỏ qua lựa chọn này.
            </p>
            <Button htmlType="submit" loading={busy === 'preview'} disabled={readOnly || count > 200}>Kiểm tra danh sách</Button>
        </Form>
        {errors.length > 0 && <Alert type="error" showIcon message="Chưa hoàn tất yêu cầu. Kiểm tra các lỗi bên dưới."
            description={<ul className="mt-2 max-h-56 space-y-1 overflow-y-auto text-xs">
                {errors.map((error, index) => <li key={error.field + ':' + index}>{error.text}</li>)}
            </ul>} />}
        {rows && <div className="space-y-3">
            <div className="text-sm font-medium">Đã kiểm tra {rows.length.toLocaleString('vi-VN')} tài khoản</div>
            <Table<PreviewRow> size="small" rowKey="line" dataSource={rows} pagination={rows.length > 10 ? { pageSize: 10, showSizeChanger: false, simple: compact } : false}
                showHeader={!compact} tableLayout="fixed" scroll={compact ? undefined : { x: 740 }}
                columns={compact ? [{ key: 'row', render: (_, row) => <div className="space-y-1 py-1 text-xs">
                    <div className="flex gap-2"><span className="text-slate-500">Dòng {row.line}</span>{account(row)}</div>
                    <div>#{row.server_game_id} · {row.server_name} / #{row.category_id} · {row.category_name}</div>
                    <strong>{row.price.toLocaleString('vi-VN')}đ</strong><div>{rowDescription(row)}</div>
                </div> }] : [
                    { title: 'Dòng', dataIndex: 'line', width: 58 },
                    { title: 'Tài khoản', key: 'account', width: '23%', render: (_, row) => account(row) },
                    { title: 'Server / Danh mục', key: 'catalog', width: '26%', render: (_, row) => <div className="text-xs">
                        <div>#{row.server_game_id} · {row.server_name}</div><div>#{row.category_id} · {row.category_name}</div>
                    </div> },
                    { title: 'Giá bán', key: 'price', width: 125, render: (_, row) => row.price.toLocaleString('vi-VN') + 'đ' },
                    { title: 'Mô tả', key: 'description', render: (_, row) => rowDescription(row) },
                ]} />
            {locked && <Alert type="warning" showIcon message="Chưa xác nhận kết quả gửi."
                description="Danh sách đang được giữ nguyên. Gửi lại cùng yêu cầu để kiểm tra kết quả và tránh tạo trùng." />}
            <Space wrap>
                <Button type="primary" loading={busy === 'submit'} disabled={disabled || (busy !== null && busy !== 'submit')} onClick={() => void submit()}>
                    {locked ? 'Gửi lại cùng yêu cầu' : 'Xếp hàng ' + rows.length.toLocaleString('vi-VN') + ' tài khoản'}
                </Button>
                {!locked && <span className="text-xs text-slate-600 dark:text-slate-300">Acc chỉ mở bán sau khi tool hoàn tất đăng nhập và tải ảnh.</span>}
            </Space>
        </div>}
    </div>;
}
