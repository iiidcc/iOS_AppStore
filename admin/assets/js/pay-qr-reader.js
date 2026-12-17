// Short-lived, same-origin worker. The decoder never needs access to the form.
'use strict';
importScripts('jsqr.js?v=1.4.0');

function decode({data, width, height}) {
    const code = self.jsQR(data, width, height);
    if (!code) return null;
    const loc = code.location;
    const corners = [loc.topLeftCorner, loc.topRightCorner, loc.bottomLeftCorner, loc.bottomRightCorner];
    const xs = corners.map(p => p.x), ys = corners.map(p => p.y);
    const left = Math.max(0, Math.floor(Math.min(...xs)) - 3);
    const top = Math.max(0, Math.floor(Math.min(...ys)) - 3);
    const right = Math.min(width, Math.ceil(Math.max(...xs)) + 3);
    const bottom = Math.min(height, Math.ceil(Math.max(...ys)) + 3);
    // Reject ambiguous screenshots rather than silently picking one of two codes.
    if ((right-left)*(bottom-top) < width*height*0.85) {
        for (let y=top; y<bottom; ++y) data.fill(255, (y*width+left)*4, (y*width+right)*4);
        if (self.jsQR(data, width, height)) {
            return {error:'检测到多个二维码，请只保留一个收款码。'};
        }
    }
    return {text:code.data.trim()};
}

self.onmessage = ({data:image}) => {
    let result = decode(image);
    if (!result && Math.max(image.width, image.height)>800 && self.OffscreenCanvas) {
        // Retry at lower resolution for decorated posters and high-DPI screenshots.
        const source = new OffscreenCanvas(image.width, image.height);
        source.getContext('2d').putImageData(image,0,0);
        const small = new OffscreenCanvas(Math.ceil(image.width/2),Math.ceil(image.height/2));
        const ctx = small.getContext('2d');
        ctx.drawImage(source,0,0,small.width,small.height);
        result = decode(ctx.getImageData(0,0,small.width,small.height));
    }
    self.postMessage(result || {error:'未识别到二维码，请选择清晰完整的收款码图片，或手动粘贴链接。'});
};
