// Keeps orders in memory and saves them to one JSON file.
// Writes go to a temp file first and are then renamed, so a crash never leaves a half-written file.
import fs from 'node:fs';
import path from 'node:path';

export class Store {
  constructor(dataDir) {
    this.file = dataDir ? path.join(dataDir, 'orders.json') : null;
    this.orders = new Map();
    this.saving = Promise.resolve();

    if (this.file) {
      fs.mkdirSync(dataDir, { recursive: true });
      if (fs.existsSync(this.file)) {
        const list = JSON.parse(fs.readFileSync(this.file, 'utf8'));
        for (const order of list) this.orders.set(order.id, order);
      }
    }
  }

  get(id) {
    return this.orders.get(id) || null;
  }

  // Newest first.
  list(limit = 50) {
    return [...this.orders.values()]
      .sort((a, b) => b.created_at.localeCompare(a.created_at))
      .slice(0, limit);
  }

  pending() {
    return [...this.orders.values()].filter((o) => o.status === 'pending');
  }

  async put(order) {
    this.orders.set(order.id, order);
    await this.save();
    return order;
  }

  save() {
    if (!this.file) return Promise.resolve();
    // Queue writes so two saves never overlap.
    this.saving = this.saving.then(async () => {
      const tmp = `${this.file}.${process.pid}.tmp`;
      await fs.promises.writeFile(tmp, JSON.stringify([...this.orders.values()], null, 1));
      await fs.promises.rename(tmp, this.file);
    }).catch((err) => console.error('Could not save orders:', err.message));
    return this.saving;
  }
}
