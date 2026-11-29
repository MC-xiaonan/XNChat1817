import { validateImage } from './images.js';
const encoder = { encode: value => new TextEncoder().encode(value) };
const decoder = { decode: value => new TextDecoder('utf-8', { fatal: true }).decode(value) };
export function base64(bytes) {
  const view = new Uint8Array(bytes);
  const chunks = [];
  for (let i = 0; i < view.length; i += 32768) chunks.push(String.fromCharCode(...view.subarray(i, i + 32768)));
  return btoa(chunks.join(''));
}
export function unbase64(s) {
  return Uint8Array.from(atob(s), c => c.charCodeAt(0));
}
export function publicIdentity(key) {
  return JSON.stringify({ crv: key.crv, kty: key.kty, x: key.x, y: key.y });
}
export async function generateIdentity() {
  const keys = await crypto.subtle.generateKey({ name: 'ECDH', namedCurve: 'P-256' }, false, ['deriveBits']);
  return { privateKey: keys.privateKey, publicKey: await crypto.subtle.exportKey('jwk', keys.publicKey) };
}
async function derive(privateKey, publicKey, messageId, senderDeviceId, recipientDeviceId) {
  const peer = await crypto.subtle.importKey('jwk', publicKey, { name: 'ECDH', namedCurve: 'P-256' }, false, []);
  const secret = await crypto.subtle.deriveBits({ name: 'ECDH', public: peer }, privateKey, 256);
  const material = await crypto.subtle.importKey('raw', secret, 'HKDF', false, ['deriveKey']);
  return crypto.subtle.deriveKey({ name: 'HKDF', hash: 'SHA-256', salt: encoder.encode(messageId), info: encoder.encode(`xn-chat/v1:${senderDeviceId}:${recipientDeviceId}`) }, material, { name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
}
function aad(context, recipientDeviceId) {
  return encoder.encode(JSON.stringify([1, context.messageId, String(context.conversationId), String(context.senderId), context.senderDeviceId, recipientDeviceId]));
}
export async function encryptFor(identity, recipient, context, payload) {
  const key = await derive(identity.privateKey, recipient.publicKey, context.messageId, context.senderDeviceId, recipient.id);
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const plaintext = encoder.encode(JSON.stringify(payload));
  const ciphertext = await crypto.subtle.encrypt({ name: 'AES-GCM', iv, additionalData: aad(context, recipient.id) }, key, plaintext);
  return { deviceId: recipient.id, iv: base64(iv), ciphertext: base64(ciphertext) };
}
export async function decryptEnvelope(identity, deviceId, envelope) {
  const context = { ...envelope, messageId: envelope.messageId };
  const key = await derive(identity.privateKey, envelope.senderPublicKey, envelope.messageId, envelope.senderDeviceId, deviceId);
  const bytes = await crypto.subtle.decrypt({ name: 'AES-GCM', iv: unbase64(envelope.iv), additionalData: aad(context, deviceId) }, key, unbase64(envelope.ciphertext));
  const payload = JSON.parse(decoder.decode(bytes));
  if (payload.version !== 1 || typeof payload.text !== 'string' || payload.text.length > 16000 || (payload.type && !['text', 'image'].includes(payload.type))) throw new Error('消息格式不受支持');
  if (payload.type === 'image') validateImage(payload.image);
  else if (payload.image) throw new Error('图片消息类型无效');
  return payload;
}
