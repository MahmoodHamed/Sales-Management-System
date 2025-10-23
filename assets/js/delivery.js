// function selectItem(barcode, name) {
//     const product = items.find(item => item.barcode === barcode);
//     if (!product || product.quantity <= 0) return;

//     const retail_price = parseFloat(product.retail_price);
//     const retail_price_two = product.retail_price_two ? parseFloat(product.retail_price_two) : 0;

//     const existingItem = selectedItems.find(item => item.barcode === barcode);
//     if (existingItem) {
//         existingItem.quantity++;
//         existingItem.price = calculateTotalPrice(retail_price, retail_price_two, existingItem.quantity) / existingItem.quantity;
//     } else {
//         selectedItems.push({
//             barcode,
//             name,
//             price: retail_price,
//             retail_price,
//             retail_price_two,
//             quantity: 1
//         });
//     }

//     updateDisplay();
//     document.getElementById('submitBtn').disabled = false;
// }
