# web_auto 1.9.10: chờ server đăng acc và xử lý Carot đối soát

## Triển khai

1. Dừng tool cũ; giữ nguyên suite-data, data, ảnh, cấu hình và toàn bộ nhật ký.
2. Cập nhật các file PHP, routes, tài nguyên admin và toàn bộ public/build trong gói backend. Nếu triển khai từ source thì chạy npm run build.
3. Chạy php artisan optimize:clear. Bản 1.9.10 không có migration mới. Các migration nền của bản cũ (unified_tool_state và carot_pricing_and_receipts) vẫn phải có nếu nâng từ bản quá cũ.
4. Mở tool 1.9.10, giữ nguyên cấu trúc runtime và cập nhật cả desktop lẫn DragonBoy250_CMD.
5. Không thay APP_KEY, NRO_CREDENTIAL_KEY hay HMAC khi nâng cấp.

## Chờ server 20 phút

Sau một lượt thử đủ toàn bộ proxy cấu hình và IP máy, nếu tất cả đều không kết nối/không phản hồi hoặc báo bảo trì, tool ghi lịch chờ 20 phút theo địa chỉ + cổng đăng nhập. Đó là lịch thử lại, không phải kết luận chắc chắn server bảo trì.

Trong thời gian này, backend không cấp thêm job của endpoint đó; các job đã nhận giữ tiến độ, nhả luồng và chưa mở lại đăng nhập. Server khác và upload ảnh đã chụp vẫn chạy. Server có alias cùng địa chỉ/cổng dùng chung lịch; cùng địa chỉ nhưng khác cổng được tách riêng. Hết hạn tự tiếp tục; nếu game đã báo thời gian chờ riêng dài hơn thì giữ thời gian dài hơn đó.

Chỉ bận proxy, chưa thử đủ tuyến, đã vào được nhân vật, sai mật khẩu, chưa có nhân vật, lỗi ảnh/đồ/map và chờ đăng nhập thông thường không tạo lịch tạm dừng toàn server. Lịch được lưu trong data/server-cooldowns.json (vị trí thư mục dữ liệu tool đang dùng) và gửi theo pausedServers khi sync.

## Admin xử lý Carot

Vào Admin → Nạp Carot → menu hoặc chi tiết đơn đang Đang đối soát. Người dùng cần quyền carot-recharges.manage.

- Xác nhận hoàn thành: ghi nhận đã kiểm tra kết quả nạp; có thể nhập ID TOPUP và số dư đại lý sau nạp. Không gửi thêm lượt nạp.
- Hoàn tiền: hoàn chính xác giá khách đã trả vào ví, không dùng mệnh giá thẻ. Ví dụ mệnh giá 10.000đ, khách trả 9.000đ thì hoàn 9.000đ.
- Cả hai thao tác cần ghi chú và xác nhận đã kiểm tra Bangiftcode. Chỉ áp dụng đơn pending có journal đối soát hợp lệ (State 1). Chưa áp dụng đơn đang gửi thực tế, pending chưa có journal, hoặc đã xác nhận thành công.
- Chốt trạng thái, giao dịch ví và audit nằm trong cùng transaction có khóa đơn. Gửi lặp cùng yêu cầu không hoàn tiền hai lần; yêu cầu mâu thuẫn bị từ chối.
- Giữ journal và phản hồi cũ để đối chiếu. Tool nhận order_resolved, dừng đối soát/đồng bộ đơn đó, giữ dấu chốt qua restart và không nạp lại. Đơn được admin chốt lúc tool đang chờ retry cũng được gửi kèm lần lấy pending tiếp theo qua watch_ids/admin_resolutions; không thêm lượt gọi API riêng.

## Kiểm chứng

- Backend: 87 tests, 1781 assertions (AccountAutoTest, CarotManualResolutionTest, CarotPricingTest), SQLite trong RAM.
- Admin: TypeScript và Vite build đạt.
- Tool đăng acc: 360 offline checks và 14 kiểm tra lịch chờ/atomic IPC riêng; CMD verify-worker gồm kiểm tra đủ tuyến, đồng hồ, cô lập server và hủy phiên khi có lịch chờ chung.
- Tool Carot: 86 fake-HTTP/receipt/journal checks, bao gồm chốt admin, phản hồi thiếu dữ liệu, callback muộn và khởi động lại. Không gọi dịch vụ nạp thật.

Các kiểm thử này không thay thế kiểm tra triển khai và chạy thực tế trên production. Gói này không tự chốt hoặc hoàn tiền bất kỳ đơn thật nào.