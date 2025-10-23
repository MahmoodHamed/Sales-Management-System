        // تهيئة الباركود
        function initBarcodes() {
            document.querySelectorAll('.barcode').forEach(function(element) {
                JsBarcode(element, element.dataset.barcode, {
                    format: "CODE128",
                    width: 1,
                    height: 40,
                    displayValue: true,
                    fontSize: 8,
                    margin: 0
                });
            });
        }

        // دالة تنسيق السعر في JavaScript
        function formatPrice(price) {
            return new Intl.NumberFormat('ar-IQ', { 
                style: 'decimal',
                maximumFractionDigits: 0 
            }).format(price) + ' د.ع';
        }

        // تحميل صورة الباركود
        function downloadBarcode(barcode, productName) {
            const canvas = document.createElement('canvas');
            const ctx = canvas.getContext('2d');
            canvas.width = 200;
            canvas.height = 120;
            ctx.fillStyle = 'white';
            ctx.fillRect(0, 0, canvas.width, canvas.height);
            ctx.fillStyle = 'black';
            ctx.font = '12px Arial';
            ctx.textAlign = 'center';
            ctx.fillText(productName, canvas.width / 2, 20);
            
            const barcodeCanvas = document.createElement('canvas');
            JsBarcode(barcodeCanvas, barcode, {
                format: "CODE128",
                width: 2,
                height: 60,
                displayValue: true,
                fontSize: 12,
                margin: 0
            });
            
            ctx.drawImage(barcodeCanvas, 0, 30, canvas.width, 80);
            
            const link = document.createElement('a');
            link.download = `barcode-${productName}.png`;
            link.href = canvas.toDataURL('image/png');
            link.click();
        }

        // دالة معاينة المنتج
        window.previewItem = function(item) {
            JsBarcode("#preview-barcode", item.barcode, {
                format: "CODE128",
                width: 1,
                height: 40,
                displayValue: true,
                fontSize: 8,
                margin: 0
            });
            
            document.getElementById('preview-name').textContent = item.name;
            document.getElementById('preview-quantity').textContent = item.quantity;
            document.getElementById('preview-wholesale-price').textContent = formatPrice(item.wholesale_price);
            document.getElementById('preview-retail-price').textContent = formatPrice(item.retail_price);
            document.getElementById('preview-retail-price-two').textContent = formatPrice(item.retail_price_two);
            document.getElementById('preview-wholesale-sale-price').textContent = formatPrice(item.wholesale_sale_price);
            document.getElementById('preview-created-at').textContent = item.created_at;
            
            const previewModal = new bootstrap.Modal(document.getElementById('previewItemModal'));
            previewModal.show();
        };

        // دالة تعديل المنتج
        window.editItem = function(item) {
            document.getElementById('edit-barcode').value = item.barcode;
            document.getElementById('edit-name').value = item.name;
            document.getElementById('edit-quantity').value = item.quantity;
            document.getElementById('edit-wholesale-price').value = item.wholesale_price;
            document.getElementById('edit-retail-price').value = item.retail_price;
            document.getElementById('edit-retail-price-two').value = item.retail_price_two;
            document.getElementById('edit-wholesale-sale-price').value = item.wholesale_sale_price;
            
            const editModal = new bootstrap.Modal(document.getElementById('editItemModal'));
            editModal.show();
        };

        // دالة حذف المنتج
        window.deleteItem = function(barcode) {
            document.getElementById('delete-barcode').value = barcode;
            const deleteModal = new bootstrap.Modal(document.getElementById('deleteItemModal'));
            deleteModal.show();
        };

        // عرض رسالة النجاح
        document.addEventListener('DOMContentLoaded', function() {
            initBarcodes();
            
            const urlParams = new URLSearchParams(window.location.search);
            if (urlParams.get('success') === '1') {
                const message = decodeURIComponent(urlParams.get('message') || 'تمت العملية بنجاح');
                alert(message);
            }
        });