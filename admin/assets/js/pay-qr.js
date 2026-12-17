// The image stays in this browser. Only the existing pay_qr input is submitted.
(() => {
    'use strict';
    const get = name => document.getElementById('pay-qr-' + name);
    const link = get('link'), file = get('file'), pick = get('pick');
    const status = get('status'), undo = get('undo');
    if (!link || !file || !pick || !window.Worker) return;
    const readerUrl = new URL('pay-qr-reader.js?v=1', document.currentScript.src);
    const box = link.closest('[data-channel="transfer"]');
    const panel = link.form;
    const choice = document.querySelector('#pay-onsite input[value="transfer"]');
    let current = null, previous = '';

    function report(state, message) {
        status.dataset.state = state;
        status.setAttribute('aria-busy', String(state === 'busy'));
        status.textContent = message;
        undo.hidden = state !== 'success' || previous === link.value;
    }

    function finish() {
        if (!current) return;
        current.worker?.terminate();
        clearTimeout(current.timeout);
        current = null;
        delete box.dataset.readingQr;
        pick.removeAttribute('aria-busy');
        if (!document.querySelector('.xp-independent[data-sending]')) {
            box.querySelectorAll('.xp-actions button').forEach(button => button.disabled = false);
        }
    }

    function reset() {
        finish();
        previous = '';
        report('idle', '');
    }

    // Older Safari does not implement createImageBitmap. No external image URLs.
    async function openImage(image) {
        if (window.createImageBitmap) return createImageBitmap(image);
        return new Promise((resolve, reject) => {
            const input = new FileReader(), img = new Image();
            input.onerror = img.onerror = reject;
            img.onload = () => resolve(img);
            input.onload = () => { img.src = input.result; };
            input.readAsDataURL(image);
        });
    }

    function read(image) {
        reset();
        if (!image.size || !/^image\/(png|jpeg|webp)$/i.test(image.type)) {
            report('error', '请选择 PNG、JPG 或 WebP 格式的收款码图片。');
            return;
        }
        if (image.size > 8 * 1024 * 1024) {
            report('error', '图片超过 8 MB，请裁剪到收款码区域后重试。');
            return;
        }
        const job = current = {};
        box.dataset.readingQr = '1';
        box.querySelectorAll('.xp-actions button').forEach(button => button.disabled = true);
        pick.setAttribute('aria-busy', 'true');
        report('busy', '正在本机识别收款码…');
        const fail = message => {
            if (job !== current) return;
            finish();
            report('error', message + ' 原链接未更改。');
        };
        job.timeout = setTimeout(() => fail('识别超时，请裁剪图片或手动填写。'), 15000);
        openImage(image).then(bitmap => {
            if (job !== current) { bitmap.close?.(); return; }
            const canvas = document.createElement('canvas');
            try {
                const {width, height} = bitmap;
                if (!width || !height || width * height > 32000000 || Math.max(width,height)>12000) {
                    fail('图片尺寸不合适，请裁剪到收款码区域。');
                    return;
                }
                // Bound memory on phones; add a white margin for tightly cropped codes.
                const scale = Math.min(1, 1680 / Math.max(width, height));
                const w = Math.max(1, Math.round(width*scale)), h = Math.max(1, Math.round(height*scale));
                canvas.width = w+48;
                canvas.height = h+48;
                const ctx = canvas.getContext('2d');
                ctx.fillStyle = '#fff';
                ctx.fillRect(0, 0, canvas.width, canvas.height);
                ctx.drawImage(bitmap, 24, 24, w, h);
                const pixels = ctx.getImageData(0, 0, canvas.width, canvas.height);
                const worker = job.worker = new Worker(readerUrl);
                worker.onerror = () => fail('识别组件不可用，请刷新页面或手动填写。');
                worker.onmessage = ({data}) => {
                    if (job !== current) return;
                    if (data.error) { fail(data.error); return; }
                    // Same path constraints as xgpPayOptions. Never open a decoded URL.
                    const match = /^https:\/\/qr\.alipay\.com\/([A-Za-z0-9_-]{5,256}\/?)$/i.exec(data.text);
                    if (!match) { fail('不是支持的支付宝收款码，请检查原图。'); return; }
                    const value = 'https://qr.alipay.com/' + match[1];
                    const before = link.value;
                    finish();
                    link.value = value;
                    link.dispatchEvent(new Event('input', {bubbles:true}));
                    previous = before;
                    report('success', before === value ? '识别成功，与当前链接一致。' : '已回填链接。请核对收款账户，点击保存后生效。');
                };
                worker.postMessage(pixels, [pixels.data.buffer]);
            } finally {
                bitmap.close?.();
                canvas.width = canvas.height = 0;
            }
        }).catch(() => fail('无法读取图片，请换一张清晰的原图或手动填写。'));
    }

    pick.hidden = false;
    pick.addEventListener('click', () => file.click());
    file.addEventListener('change', () => {
        const image = file.files[0];
        file.value = ''; // Allow picking the same file again. No file in FormData.
        if (image) read(image);
    });
    undo.addEventListener('click', () => {
        link.value = previous;
        link.dispatchEvent(new Event('input', {bubbles:true}));
        link.focus();
    });
    // An old decode may not overwrite subsequent edits or a different account.
    link.addEventListener('input', reset);
    link.addEventListener('qr-saved', reset);
    box.querySelectorAll('[data-field="app_id"],[data-field="seller_id"]').forEach(el => el.addEventListener('input', reset));
    box.querySelectorAll('[data-field="env"]').forEach(el => el.addEventListener('change', reset));
    choice.addEventListener('change', reset);
    document.querySelectorAll('#pay-settings [name="entry"]').forEach(el => el.addEventListener('change', reset));
    window.addEventListener('pagehide', reset);
})();
