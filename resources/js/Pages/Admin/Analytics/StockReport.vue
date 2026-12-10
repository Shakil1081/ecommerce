<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AdminLayout from '@/Layouts/AdminLayout.vue';

type StockStatus = 'ok' | 'low' | 'out';

interface StockRow {
  variant_id: string;
  product_id: string;
  product_name: string;
  variant_label: string;
  sku: string | null;
  category_name: string | null;
  brand_name: string | null;
  physical_qty: number;
  reserved_qty: number;
  available_qty: number;
  on_order_qty: number;
  with_courier_qty: number;
  delivered_qty: number;
  returned_qty: number;
  damaged_qty: number;
  low_stock_threshold: number;
  stock_status: StockStatus;
  purchase_cost_bdt: string;
  selling_price_bdt: string;
  cost_value_bdt: string;
  retail_value_bdt: string;
}

interface PaginationLink {
  url: string | null;
  label: string;
  active: boolean;
}

interface PaginatedRows {
  data: StockRow[];
  total: number;
  from: number | null;
  to: number | null;
  links: PaginationLink[];
}

interface Summary {
  variants: number;
  physical_units: number;
  available_units: number;
  reserved_units: number;
  with_courier_units: number;
  delivered_units: number;
  returned_units: number;
  damaged_units: number;
  low_count: number;
  out_count: number;
  cost_value_bdt: string;
  retail_value_bdt: string;
}

interface Filters {
  search: string | null;
  status: 'all' | StockStatus;
  category_id: number | null;
  brand_id: number | null;
  warehouse_id: number | null;
}

interface Option {
  id: number;
  name: string;
  code?: string;
}

const props = defineProps<{
  rows: PaginatedRows;
  summary: Summary;
  filters: Filters;
  categories: Option[];
  brands: Option[];
  warehouses: Option[];
}>();

const form = reactive({
  search: props.filters.search ?? '',
  status: props.filters.status,
  category_id: props.filters.category_id ?? '',
  brand_id: props.filters.brand_id ?? '',
  warehouse_id: props.filters.warehouse_id ?? '',
});

const queryParams = computed<Record<string, string>>(() => {
  const params: Record<string, string> = {};
  if (form.search.trim() !== '') params.search = form.search.trim();
  if (form.status !== 'all') params.status = form.status;
  if (form.category_id !== '') params.category_id = String(form.category_id);
  if (form.brand_id !== '') params.brand_id = String(form.brand_id);
  if (form.warehouse_id !== '') params.warehouse_id = String(form.warehouse_id);
  return params;
});

const exportUrl = computed(() => {
  const qs = new URLSearchParams(queryParams.value).toString();
  return `/admin/analytics/stock-report/export${qs ? `?${qs}` : ''}`;
});

const applyFilters = () => {
  router.get('/admin/analytics/stock-report', queryParams.value, { preserveState: true, preserveScroll: true });
};

const setStatus = (status: Filters['status']) => {
  form.status = status;
  applyFilters();
};

const resetFilters = () => {
  form.search = '';
  form.status = 'all';
  form.category_id = '';
  form.brand_id = '';
  form.warehouse_id = '';
  applyFilters();
};

const money = (value: string): string => {
  const [whole, fraction = '00'] = value.split('.');
  const negative = whole.startsWith('-');
  const digits = negative ? whole.slice(1) : whole;
  // South Asian grouping: 12,34,567
  const last3 = digits.slice(-3);
  const rest = digits.slice(0, -3).replace(/\B(?=(\d{2})+(?!\d))/g, ',');
  const grouped = rest ? `${rest},${last3}` : last3;
  return `৳${negative ? '-' : ''}${grouped}.${fraction.padEnd(2, '0').slice(0, 2)}`;
};

const units = (n: number): string => n.toLocaleString('en-IN');

const damageRow = ref<StockRow | null>(null);
const damageForm = useForm({
  variant_id: '',
  warehouse_id: '' as number | '',
  quantity: 1,
  note: '',
});

const openDamage = (row: StockRow) => {
  damageRow.value = row;
  damageForm.reset();
  damageForm.clearErrors();
  damageForm.variant_id = row.variant_id;
  damageForm.warehouse_id = props.filters.warehouse_id ?? props.warehouses[0]?.id ?? '';
};

const closeDamage = () => {
  damageRow.value = null;
};

const submitDamage = () => {
  damageForm.post('/admin/analytics/stock-movements/damage', {
    preserveScroll: true,
    onSuccess: () => closeDamage(),
  });
};

const statusLabel: Record<StockStatus, string> = {
  ok: 'In stock',
  low: 'Low stock',
  out: 'Out of stock',
};
</script>

<template>
  <AdminLayout title="Stock Report">
    <Head title="Stock Report" />

    <div class="stock-report">
      <header class="page-head">
        <div>
          <h1>Stock Report</h1>
          <p>Current stock for every product variant, with value at cost and at selling price.</p>
        </div>
        <div class="head-actions">
          <Link href="/admin/analytics/stock-movements" class="btn-secondary">📜 Stock Movements</Link>
          <a :href="exportUrl" class="btn-export">⬇ Export CSV</a>
        </div>
      </header>

      <section class="summary-grid">
        <div class="stat">
          <span class="stat-label">Variants</span>
          <strong class="stat-value">{{ units(summary.variants) }}</strong>
        </div>
        <div class="stat">
          <span class="stat-label">Units on hand</span>
          <strong class="stat-value">{{ units(summary.physical_units) }}</strong>
          <span class="stat-sub">{{ units(summary.available_units) }} available to sell</span>
        </div>
        <div class="stat">
          <span class="stat-label">Stock value (cost)</span>
          <strong class="stat-value">{{ money(summary.cost_value_bdt) }}</strong>
        </div>
        <div class="stat">
          <span class="stat-label">Stock value (selling price)</span>
          <strong class="stat-value">{{ money(summary.retail_value_bdt) }}</strong>
        </div>
        <button type="button" class="stat stat-click is-low" @click="setStatus('low')">
          <span class="stat-label">Low stock</span>
          <strong class="stat-value">{{ units(summary.low_count) }}</strong>
        </button>
        <button type="button" class="stat stat-click is-out" @click="setStatus('out')">
          <span class="stat-label">Out of stock</span>
          <strong class="stat-value">{{ units(summary.out_count) }}</strong>
        </button>
      </section>

      <section class="stage-strip" aria-label="Units by status">
        <div class="stage">
          <span class="stage-icon">🏬</span>
          <span class="stage-label">In store</span>
          <strong>{{ units(summary.physical_units) }}</strong>
        </div>
        <div class="stage">
          <span class="stage-icon">⏳</span>
          <span class="stage-label">Reserved for orders</span>
          <strong>{{ units(summary.reserved_units) }}</strong>
        </div>
        <div class="stage">
          <span class="stage-icon">✅</span>
          <span class="stage-label">Available to sell</span>
          <strong>{{ units(summary.available_units) }}</strong>
        </div>
        <div class="stage">
          <span class="stage-icon">🚚</span>
          <span class="stage-label">With courier</span>
          <strong>{{ units(summary.with_courier_units) }}</strong>
        </div>
        <div class="stage">
          <span class="stage-icon">📦</span>
          <span class="stage-label">Delivered</span>
          <strong>{{ units(summary.delivered_units) }}</strong>
        </div>
        <div class="stage">
          <span class="stage-icon">↩️</span>
          <span class="stage-label">Returned</span>
          <strong>{{ units(summary.returned_units) }}</strong>
        </div>
        <div class="stage">
          <span class="stage-icon">💔</span>
          <span class="stage-label">Damaged</span>
          <strong>{{ units(summary.damaged_units) }}</strong>
        </div>
      </section>

      <section class="filters">
        <input
          v-model="form.search"
          type="search"
          class="input search"
          placeholder="Search product, SKU or barcode…"
          @keyup.enter="applyFilters"
        >
        <select v-model="form.status" class="input" @change="applyFilters">
          <option value="all">All stock levels</option>
          <option value="ok">In stock</option>
          <option value="low">Low stock</option>
          <option value="out">Out of stock</option>
        </select>
        <select v-model="form.category_id" class="input" @change="applyFilters">
          <option value="">All categories</option>
          <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option>
        </select>
        <select v-model="form.brand_id" class="input" @change="applyFilters">
          <option value="">All brands</option>
          <option v-for="b in brands" :key="b.id" :value="b.id">{{ b.name }}</option>
        </select>
        <select v-model="form.warehouse_id" class="input" @change="applyFilters">
          <option value="">All warehouses</option>
          <option v-for="w in warehouses" :key="w.id" :value="w.id">{{ w.name }}</option>
        </select>
        <button type="button" class="btn-apply" @click="applyFilters">Search</button>
        <button type="button" class="btn-reset" @click="resetFilters">Reset</button>
      </section>

      <div class="table-card">
        <div class="table-scroll">
          <table>
            <thead>
              <tr>
                <th>Product</th>
                <th>SKU</th>
                <th>Category / Brand</th>
                <th class="num">In store</th>
                <th class="num">Reserved</th>
                <th class="num">Available</th>
                <th class="num">With courier</th>
                <th class="num">Delivered</th>
                <th class="num">Returned</th>
                <th class="num">Damaged</th>
                <th>Status</th>
                <th class="num">Unit cost</th>
                <th class="num">Value (cost)</th>
                <th class="num">Value (price)</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in rows.data" :key="row.variant_id">
                <td>
                  <Link :href="`/admin/products/${row.product_id}/edit`" class="product-link">{{ row.product_name }}</Link>
                  <span class="variant">{{ row.variant_label }}</span>
                </td>
                <td class="mono">{{ row.sku || '—' }}</td>
                <td>
                  {{ row.category_name || '—' }}
                  <span class="variant">{{ row.brand_name || 'No brand' }}</span>
                </td>
                <td class="num">{{ units(row.physical_qty) }}</td>
                <td class="num">{{ units(row.reserved_qty) }}</td>
                <td class="num strong">{{ units(row.available_qty) }}</td>
                <td class="num">{{ units(row.with_courier_qty) }}</td>
                <td class="num">{{ units(row.delivered_qty) }}</td>
                <td class="num">{{ units(row.returned_qty) }}</td>
                <td class="num">{{ units(row.damaged_qty) }}</td>
                <td>
                  <span class="pill" :class="`pill-${row.stock_status}`">{{ statusLabel[row.stock_status] }}</span>
                  <span v-if="row.stock_status !== 'out'" class="variant">alert at {{ row.low_stock_threshold }}</span>
                </td>
                <td class="num">{{ money(row.purchase_cost_bdt) }}</td>
                <td class="num">{{ money(row.cost_value_bdt) }}</td>
                <td class="num">{{ money(row.retail_value_bdt) }}</td>
                <td>
                  <Link :href="`/admin/analytics/stock-movements?variant_id=${row.variant_id}`" class="history-link">History</Link>
                  <button type="button" class="damage-link" :disabled="row.available_qty <= 0" @click="openDamage(row)">Mark damaged</button>
                </td>
              </tr>
              <tr v-if="rows.data.length === 0">
                <td colspan="15" class="empty">No products match these filters.</td>
              </tr>
            </tbody>
          </table>
        </div>

        <div v-if="rows.links.length > 3" class="pagination">
          <span>Showing {{ rows.from || 0 }}–{{ rows.to || 0 }} of {{ rows.total }}</span>
          <div class="pages">
            <template v-for="(link, i) in rows.links" :key="i">
              <Link v-if="link.url" :href="link.url" class="page" :class="{ active: link.active }" preserve-scroll v-html="link.label" />
              <span v-else class="page disabled" v-html="link.label" />
            </template>
          </div>
        </div>
      </div>
    </div>

    <div v-if="damageRow" class="modal-backdrop" @click.self="closeDamage">
      <form class="modal" @submit.prevent="submitDamage">
        <h2>Mark damaged</h2>
        <p class="modal-sub">{{ damageRow.product_name }} · {{ damageRow.variant_label }} <span class="mono">{{ damageRow.sku }}</span></p>
        <p class="modal-hint">Damaged units are removed from stock and logged in Stock Movements. Reserved units can't be written off.</p>

        <label class="field">
          <span>Warehouse</span>
          <select v-model="damageForm.warehouse_id" class="input" required>
            <option v-for="w in warehouses" :key="w.id" :value="w.id">{{ w.name }}</option>
          </select>
        </label>
        <label class="field">
          <span>Damaged quantity</span>
          <input v-model.number="damageForm.quantity" type="number" min="1" class="input" required>
        </label>
        <label class="field">
          <span>Note (what happened)</span>
          <input v-model="damageForm.note" type="text" maxlength="255" class="input" placeholder="e.g. broken in storage, water damage">
        </label>

        <p v-for="(msg, key) in damageForm.errors" :key="key" class="form-error">{{ msg }}</p>

        <div class="modal-actions">
          <button type="button" class="btn-reset" @click="closeDamage">Cancel</button>
          <button type="submit" class="btn-danger" :disabled="damageForm.processing">Write off</button>
        </div>
      </form>
    </div>
  </AdminLayout>
</template>

<style lang="scss" scoped>
.stock-report {
  display: flex;
  flex-direction: column;
  gap: 20px;
}

.page-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 16px;
  flex-wrap: wrap;

  h1 {
    margin: 0 0 4px;
    font-size: 24px;
    color: $color-neutral-900;
  }

  p {
    margin: 0;
    color: $color-neutral-500;
    font-size: 14px;
  }
}

.btn-export {
  padding: 10px 18px;
  border-radius: 10px;
  background: $color-primary-600;
  color: #ffffff;
  font-weight: 600;
  font-size: 14px;
  text-decoration: none;
  white-space: nowrap;

  &:hover {
    background: $color-primary-700;
  }
}

.head-actions {
  display: flex;
  gap: 8px;
  flex-wrap: wrap;
}

.btn-secondary {
  padding: 10px 16px;
  border-radius: 10px;
  border: 1px solid $color-neutral-300;
  background: #ffffff;
  color: $color-neutral-800;
  font-weight: 600;
  font-size: 14px;
  text-decoration: none;
  white-space: nowrap;
}

.stage-strip {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
  background: #ffffff;
  border: 1px solid $color-neutral-200;
  border-radius: 12px;
  overflow: hidden;

  .stage {
    display: flex;
    flex-direction: column;
    gap: 2px;
    padding: 12px 14px;
    border-right: 1px solid $color-neutral-100;

    &:last-child {
      border-right: none;
    }
  }

  .stage-icon {
    font-size: 16px;
  }

  .stage-label {
    font-size: 12px;
    color: $color-neutral-500;
  }

  strong {
    font-size: 20px;
    color: $color-neutral-900;
    font-variant-numeric: tabular-nums;
  }
}

.history-link {
  font-size: 12px;
  font-weight: 600;
  color: $color-primary-600;
  white-space: nowrap;
}

.damage-link {
  display: block;
  margin-top: 4px;
  padding: 0;
  border: 0;
  background: none;
  font-size: 12px;
  font-weight: 600;
  color: #b91c1c;
  white-space: nowrap;
  cursor: pointer;

  &:disabled {
    color: #9ca3af;
    cursor: not-allowed;
  }
}

.modal-backdrop {
  position: fixed;
  inset: 0;
  z-index: 1000;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 16px;
  background: rgba(15, 23, 42, 0.5);
}

.modal {
  width: 100%;
  max-width: 440px;
  padding: 20px;
  border-radius: 12px;
  background: #fff;
  box-shadow: 0 20px 50px rgba(0, 0, 0, 0.25);

  h2 {
    margin: 0 0 4px;
    font-size: 18px;
  }
}

.modal-sub {
  margin: 0 0 8px;
  font-size: 13px;
  color: #374151;
}

.modal-hint {
  margin: 0 0 14px;
  font-size: 12px;
  color: #6b7280;
}

.field {
  display: flex;
  flex-direction: column;
  gap: 4px;
  margin-bottom: 12px;
  font-size: 13px;
  font-weight: 600;

  .input {
    width: 100%;
  }
}

.form-error {
  margin: 0 0 8px;
  font-size: 12px;
  color: #b91c1c;
}

.modal-actions {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

.btn-danger {
  padding: 8px 16px;
  border: 0;
  border-radius: 8px;
  background: #dc2626;
  color: #fff;
  font-weight: 600;
  cursor: pointer;

  &:disabled {
    opacity: 0.6;
  }
}

.summary-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
  gap: 12px;
}

.stat {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 16px;
  background: #ffffff;
  border: 1px solid $color-neutral-200;
  border-radius: 12px;
  text-align: left;
  font: inherit;

  .stat-label {
    font-size: 12px;
    font-weight: 600;
    color: $color-neutral-500;
    text-transform: uppercase;
    letter-spacing: 0.03em;
  }

  .stat-value {
    font-size: 22px;
    color: $color-neutral-900;
    font-variant-numeric: tabular-nums;
  }

  .stat-sub {
    font-size: 12px;
    color: $color-neutral-500;
  }

  &.stat-click {
    cursor: pointer;

    &:hover {
      border-color: $color-neutral-400;
    }
  }

  &.is-low .stat-value {
    color: #b45309;
  }

  &.is-out .stat-value {
    color: #b91c1c;
  }
}

.filters {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  padding: 14px;
  background: #ffffff;
  border: 1px solid $color-neutral-200;
  border-radius: 12px;

  .input {
    padding: 9px 12px;
    border: 1px solid $color-neutral-300;
    border-radius: 8px;
    font-size: 14px;
    background: #ffffff;
    color: $color-neutral-900;
    min-width: 0;

    &:focus {
      outline: none;
      border-color: $color-primary-500;
    }
  }

  .search {
    flex: 1 1 240px;
  }

  .btn-apply,
  .btn-reset {
    padding: 9px 16px;
    border-radius: 8px;
    font-size: 14px;
    font-weight: 600;
    cursor: pointer;
  }

  .btn-apply {
    background: $color-neutral-800;
    color: #ffffff;
    border: none;
  }

  .btn-reset {
    background: #ffffff;
    color: $color-neutral-700;
    border: 1px solid $color-neutral-300;
  }
}

.table-card {
  background: #ffffff;
  border: 1px solid $color-neutral-200;
  border-radius: 12px;
  overflow: hidden;
}

.table-scroll {
  overflow-x: auto;
}

table {
  width: 100%;
  border-collapse: collapse;
  font-size: 14px;

  th {
    text-align: left;
    padding: 12px 14px;
    background: $color-neutral-50;
    color: $color-neutral-600;
    font-size: 12px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.03em;
    border-bottom: 1px solid $color-neutral-200;
    white-space: nowrap;
  }

  td {
    padding: 12px 14px;
    border-bottom: 1px solid $color-neutral-100;
    color: $color-neutral-800;
    vertical-align: top;
  }

  .num {
    text-align: right;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
  }

  .strong {
    font-weight: 700;
  }

  .mono {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 13px;
    white-space: nowrap;
  }

  .variant {
    display: block;
    font-size: 12px;
    color: $color-neutral-500;
    margin-top: 2px;
  }

  .product-link {
    font-weight: 600;
    color: $color-neutral-900;
    text-decoration: none;

    &:hover {
      color: $color-primary-600;
      text-decoration: underline;
    }
  }

  .empty {
    text-align: center;
    padding: 40px;
    color: $color-neutral-500;
  }
}

.pill {
  display: inline-block;
  padding: 3px 10px;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 700;
  white-space: nowrap;

  &.pill-ok {
    background: #dcfce7;
    color: #166534;
  }

  &.pill-low {
    background: #fef3c7;
    color: #92400e;
  }

  &.pill-out {
    background: #fee2e2;
    color: #991b1b;
  }
}

.pagination {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
  padding: 12px 14px;
  font-size: 13px;
  color: $color-neutral-600;

  .pages {
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
  }

  .page {
    padding: 6px 10px;
    border: 1px solid $color-neutral-200;
    border-radius: 6px;
    color: $color-neutral-700;
    text-decoration: none;

    &.active {
      background: $color-primary-600;
      border-color: $color-primary-600;
      color: #ffffff;
    }

    &.disabled {
      opacity: 0.4;
    }
  }
}
</style>
