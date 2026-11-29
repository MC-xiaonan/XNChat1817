// One IndexedDB per forum URL + account. CryptoKey stays non-extractable.
export class LocalStore {
  constructor(scope) { this.name = `xn-chat-v1:${scope}`; }
  async open() {
    if (this.db) return this;
    this.db = await new Promise((resolve, reject) => {
      const r = indexedDB.open(this.name, 2);
      r.onupgradeneeded = () => {
        const db = r.result;
        if (!db.objectStoreNames.contains('meta')) db.createObjectStore('meta');
        if (!db.objectStoreNames.contains('messages')) db.createObjectStore('messages', { keyPath: 'id' }).createIndex('conversationId', 'conversationId');
        if (!db.objectStoreNames.contains('images')) db.createObjectStore('images');
      };
      r.onsuccess = () => resolve(r.result);
      r.onerror = () => reject(r.error);
      r.onblocked = () => reject(new Error('请关闭其他聊天标签页后重试'));
    });
    this.db.onversionchange = () => { this.db.close(); this.db = null; };
    return this;
  }
  transaction(store, mode, action) {
    return new Promise((resolve, reject) => {
      const tx = this.db.transaction(store, mode);
      let result;
      tx.oncomplete = () => resolve(result);
      tx.onerror = () => reject(tx.error);
      tx.onabort = () => reject(tx.error || new Error('本地存储操作中断'));
      try {
        const request = action(tx.objectStore(store));
        request.onsuccess = () => { result = request.result; };
      } catch (error) { tx.abort(); reject(error); }
    });
  }
  getMeta(key) { return this.transaction('meta', 'readonly', s => s.get(key)); }
  setMeta(key, value) { return this.transaction('meta', 'readwrite', s => s.put(value, key)); }
  getMessage(id) { return this.transaction('messages', 'readonly', s => s.get(id)); }
  putMessage(message) { return this.transaction('messages', 'readwrite', s => s.put(message)); }
  messages(conversationId) { return this.transaction('messages', 'readonly', s => s.index('conversationId').getAll(String(conversationId))); }
  allMessages() { return this.transaction('messages', 'readonly', s => s.getAll()); }
  getImage(id) { return this.transaction('images', 'readonly', s => s.get(id)); }
  putImage(id, blob) { return this.transaction('images', 'readwrite', s => s.put(blob, id)); }
  clearImages() { return this.transaction('images', 'readwrite', s => s.clear()); }
  clearMessages() { return this.transaction('messages', 'readwrite', s => s.clear()); }
  async importMessages(messages) {
    await new Promise((resolve, reject) => {
      const tx = this.db.transaction('messages', 'readwrite');
      tx.oncomplete = resolve; tx.onerror = () => reject(tx.error); tx.onabort = () => reject(tx.error);
      const s = tx.objectStore('messages');
      for (const message of messages) s.put(message);
    });
  }
}
