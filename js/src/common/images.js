import { base64, unbase64 } from './crypto.js';
export const MAX_ORIGINAL_BYTES = 10 * 1024 * 1024;
export const MAX_PREVIEW_BYTES = 1024 * 1024;
const ALLOWED = ['image/jpeg', 'image/png', 'image/webp'];
const encoder = { encode: value => new TextEncoder().encode(value) };
export function validateDescriptor(value) {
  if (!value || !/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(value.id) || !ALLOWED.includes(value.mime) || !Number.isInteger(value.size) || value.size < 1 || value.size > MAX_ORIGINAL_BYTES || !Number.isInteger(value.width) || !Number.isInteger(value.height) || value.width < 1 || value.height < 1 || value.width * value.height > 40000000) throw new Error('图片描述无效');
  if (typeof value.key !== 'string' || unbase64(value.key).length !== 32) throw new Error('图片密钥无效');
  return value;
}
export function validateImage(image) {
  if (!image || typeof image.sendOriginal !== 'boolean') throw new Error('图片原图选项无效');
  validateDescriptor(image.preview);
  if (image.preview.size > MAX_PREVIEW_BYTES) throw new Error('预览图过大');
  if (image.sendOriginal) validateDescriptor(image.original);
  else if (image.original != null) throw new Error('未选择原图时不能携带原图');
  return image;
}
export function attachmentAAD(id, conversationId, variant) {
  return encoder.encode(JSON.stringify(['xn-chat-attachment/v1', id, String(conversationId), variant]));
}
export async function encryptImage(blob, conversationId, variant, dimensions) {
  const id = crypto.randomUUID();
  const rawKey = crypto.getRandomValues(new Uint8Array(32));
  const key = await crypto.subtle.importKey('raw', rawKey, 'AES-GCM', false, ['encrypt']);
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const ciphertext = await crypto.subtle.encrypt({ name: 'AES-GCM', iv, additionalData: attachmentAAD(id, conversationId, variant) }, key, await blob.arrayBuffer());
  return {
    descriptor: { id, key: base64(rawKey), mime: blob.type, size: blob.size, width: dimensions.width, height: dimensions.height },
    upload: { id, conversationId: String(conversationId), variant, iv: base64(iv), ciphertext: base64(ciphertext) }
  };
}
export async function decryptImage(attachment, descriptor, conversationId, variant) {
  validateDescriptor(descriptor);
  if (attachment.id !== descriptor.id || attachment.variant !== variant) throw new Error('图片附件不匹配');
  if (typeof attachment.ciphertext !== 'string' || attachment.ciphertext.length > Math.ceil((descriptor.size + 16) / 3) * 4 + 4) throw new Error('图片密文长度无效');
  const key = await crypto.subtle.importKey('raw', unbase64(descriptor.key), 'AES-GCM', false, ['decrypt']);
  const bytes = await crypto.subtle.decrypt({ name: 'AES-GCM', iv: unbase64(attachment.iv), additionalData: attachmentAAD(descriptor.id, conversationId, variant) }, key, unbase64(attachment.ciphertext));
  if (bytes.byteLength !== descriptor.size) throw new Error('图片大小校验失败');
  const blob = new Blob([bytes], { type: descriptor.mime });
  await assertImageSignature(blob);
  return blob;
}
export async function assertImageSignature(blob) {
  const bytes = new Uint8Array(await blob.slice(0, 16).arrayBuffer());
  const mime = bytes[0] === 255 && bytes[1] === 216 && bytes[2] === 255 ? 'image/jpeg'
    : bytes[0] === 137 && bytes[1] === 80 && bytes[2] === 78 && bytes[3] === 71 && bytes[4] === 13 && bytes[5] === 10 && bytes[6] === 26 && bytes[7] === 10 ? 'image/png'
      : String.fromCharCode(...bytes.slice(0, 4)) === 'RIFF' && String.fromCharCode(...bytes.slice(8, 12)) === 'WEBP' ? 'image/webp' : null;
  if (mime !== blob.type) throw new Error('仅支持真实的 JPEG、PNG、WebP 图片，不支持 SVG、GIF 或 HEIC');
}
export async function prepareImage(file) {
  if (!ALLOWED.includes(file.type) || file.size < 1 || file.size > MAX_ORIGINAL_BYTES) throw new Error('请选择 10 MB 以内的 JPEG、PNG 或 WebP 图片');
  await assertImageSignature(file);
  let bitmap;
  try { bitmap = await createImageBitmap(file); } catch (_) { throw new Error('浏览器无法解码此图片，请转换为 JPEG 或 PNG 后重试'); }
  try {
    const { width, height } = bitmap;
    if (width * height > 40000000) throw new Error('图片分辨率不能超过 4000 万像素');
    let scale = Math.min(1, 1600 / Math.max(width, height));
    const canvas = document.createElement('canvas');
    let best;
    for (let round = 0; round < 4; round++) {
      canvas.width = Math.max(1, Math.round(width * scale)); canvas.height = Math.max(1, Math.round(height * scale));
      const context = canvas.getContext('2d');
      if (!context) throw new Error('浏览器不支持图片压缩');
      context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
      for (const quality of [0.8, 0.65, 0.5]) {
        let blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/webp', quality));
        if (!blob || blob.type !== 'image/webp') blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', quality));
        if (blob && (!best || blob.size < best.blob.size)) best = { blob, width: canvas.width, height: canvas.height };
        if (blob && blob.size <= MAX_PREVIEW_BYTES) return { preview: blob, previewDimensions: { width: canvas.width, height: canvas.height }, originalDimensions: { width, height } };
      }
      scale *= 0.7;
    }
    if (!best || best.blob.size > MAX_PREVIEW_BYTES) throw new Error('图片压缩后仍过大，请选择较小图片');
    return { preview: best.blob, previewDimensions: { width: best.width, height: best.height }, originalDimensions: { width, height } };
  } finally { bitmap.close(); }
}
