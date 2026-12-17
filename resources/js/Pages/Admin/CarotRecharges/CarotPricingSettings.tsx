import { useState } from 'react';
import axios from 'axios';
import { Button, Card, Form, InputNumber, Alert, message } from 'antd';

export interface CarotPrice { amount: number; price: number; }
export interface CarotPricingData { prices: CarotPrice[]; version: string; }

export default function CarotPricingSettings({ pricing }: { pricing: CarotPricingData }) {
    const [form] = Form.useForm<CarotPricingData>();
    const [saving, setSaving] = useState(false);
    const save = async (values: CarotPricingData) => {
        if (saving) return;
        setSaving(true);
        try {
            const response = await axios.put('/admin/carot-recharges/pricing', { prices: values.prices });
            if (response.data?.success !== true || !Array.isArray(response.data?.data?.prices)) throw new Error('Invalid acknowledgment');
            form.setFieldsValue(response.data.data);
            message.success('Đã cập nhật giá nạp Carot. Các đơn đã tạo giữ nguyên giá đã trả.');
        } catch (error) {
            message.error(axios.isAxiosError(error) ? error.response?.data?.message || 'Chưa lưu được bảng giá. Vui lòng thử lại.' : 'Chưa xác nhận được bảng giá.');
        } finally { setSaving(false); }
    };
    return <Card size="small" title="Giá bán nạp Carot" className="mb-5">
        <Alert type="info" showIcon className="mb-4" message="Mệnh giá là số tiền nạp vào game; giá bán là số tiền trừ ví khách."
            description="Đổi giá chỉ áp dụng cho đơn mới. Khi hoàn đơn lỗi, hệ thống hoàn đúng số tiền khách đã trả." />
        <Form form={form} layout="vertical" initialValues={pricing} onFinish={save} disabled={saving}>
            <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-2 lg:grid-cols-3">
                {pricing.prices.map((row, index) => <div key={row.amount}>
                    <Form.Item name={['prices', index, 'amount']} hidden><InputNumber /></Form.Item>
                    <Form.Item name={['prices', index, 'price']} label={'Mệnh giá '+row.amount.toLocaleString('vi-VN')+'đ'}
                        rules={[{ required: true, type: 'number', min: 1, max: 9999999999, message: 'Giá phải là số nguyên từ 1đ đến 9.999.999.999đ.' }]}>
                        <InputNumber<number> min={1} max={9999999999} precision={0} addonAfter="đ" className="w-full"
                            formatter={value => String(value ?? '').replace(/\B(?=(\d{3})+(?!\d))/g, '.')}
                            parser={value => Number((value || '').replace(/\./g, ''))} />
                    </Form.Item>
                </div>)}
            </div>
            <Button type="primary" htmlType="submit" loading={saving}>Lưu giá bán</Button>
        </Form>
    </Card>;
}
