<script setup lang="ts">
import { computed, reactive } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AdminLayout from '@/Layouts/AdminLayout.vue';

interface MovementRow {
  id: number;
  created_at: string | null;
  type: string;
  type_label: string;
  product_id: string | null;
  product_name: string;
  variant_label: string;
  sku: string | null;
  warehouse: string | null;
  order_id: number | null;
  order_number: string | null;
  reference: string | null;
  physical_change: number;
  reserved_change: number;
  physical_after: number;
  reserved_after: number;
  note: string | null;
  user: string;
}

interface PaginationLink {
  url: string | null;
  label: string;
  active: boolean;
}

interface Filters {
  search: string | null;
  type: string | null;
  warehouse_id: number | null;
  variant_id: string | null;
  date_from: string | null;
  date_to: string | null;
}

const props = defineProps<{
  movements: { data: MovementRow[]; total: number; from: number | null; to: number | null; links: PaginationLink[] };
  totals: { units_in: number; units_out: number };
  filters: Filters;
  types: Record<string, string>;
  warehouses: { id: number; name: string }[];
}>();

const form = reactive({
  search: props.filters.search ?? '',
  type: props.filters.type ?? '',
  warehouse_id: props.filters.warehouse_id ?? '',
  date_from: props.filters.date_from ?? '',
  date_to: props.filters.date_to ?? '',
});

const params = computed<Record<string, string>>(() => {
  const p: Record<string, string> = {};
  if (form.search.trim()) p.search = form.search.trim();
  if (form.type) p.type = form.type;
  if (form.warehouse_id !== '') p.warehouse_id = String(form.warehouse_id);
  if (form.date_from) p.date_from = form.date_from;
  if (form.date_to) p.date_to = form.date_to;
  if (props.filters.variant_id) p.variant_id = props.filters.variant_id;
  return p;
});

const exportUrl = computed(() => {
  const qs = new URLSearchParams(params.value).toString();
  return `/admin/analytics/stock-movements/export${qs ? `?${qs}` : ''}`;
});

const apply = () => {
  router.get('/admin/analytics/stock-movements', params.value, { preserveState: true, preserveScroll: true });
};

const reset = () => {
  router.get('/admin/analytics/stock-movements');
};

const signed = (n: number): string => (n > 0 ? `+${n}` : n === 0 ? '—' : String(n));

const singleItem = computed(() => (props.filters.variant_id && props.movements.data[0]) || null);
</script>

<template>
  <AdminLayout title="Stock Movements">
    <Head title="Stock Movements" />

    <div class="movements">
      <header class="page-head">
        <div>
          <Link href="/admin/analytics/stock-report" class="back">← Stock Report</Link>
          <h1>Stock Movements</h1>
          <p v-if="singleItem">
            History for <strong>{{ singleItem.product_name }}</strong> ({{ singleItem.variant_label }}, {{ singleItem.sku }})
          </p>
          <p v-else>Every change to stock: purchases received, orders reserved and shipped, returns and adjustments.</p>
        </div>
        <a :href="exportUrl" class="btn-export">⬇ Export CSV</a>
      </header>

      <section class="totals">
        <div><span>Units in</span><strong class="in">+{{ totals.units_in.toLocaleString('en-IN') }}</strong></div>
        <div><span>Units out</span><strong class="out">-{{ totals.units_out.toLocaleString('en-IN') }}</strong></div>
        <div><span>Movements</span><strong>{{ movements.total.toLocaleString('en-IN') }}</strong></div>
      </section>

      <section class="filters">
        <input v-model="form.search" type="search" class="input grow" placeholder="Product, SKU, order or reference…" @keyup.enter="apply">
        <select v-model="form.type" class="input" @change="apply">
          <option value="">All movement types</option>
          <option v-for="(label, key) in types" :key="key" :value="key">{{ label }}</option>
        </select>
        <select v-model="form.warehouse_id" class="input" @change="apply">
          <option value="">All warehouses</option>
          <option v-for="w in warehouses" :key="w.id" :value="w.id">{{ w.name }}</option>
        </select>
        <label class="date">From <input v-model="form.date_from" type="date" class="input" @change="apply"></label>
        <label class="date">To <input v-model="form.date_to" type="date" class="input" @change="apply"></label>
        <button type="button" class="btn-apply" @click="apply">Search</button>
        <button type="button" class="btn-reset" @click="reset">Reset</button>
      </section>

      <div class="table-card">
        <div class="table-scroll">
          <table>
            <thead>
              <tr>
                <th>Date</th>
                <th>Type</th>
                <th>Product</th>
                <th>Order / Ref</th>
                <th class="num">In store</th>
                <th class="num">Reserved</th>
                <th class="num">In store after</th>
                <th class="num">Reserved after</th>
                <th>By</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="m in movements.data" :key="m.id">
                <td class="nowrap">{{ m.created_at }}</td>
                <td><span class="type" :class="`type-${m.type}`">{{ m.type_label }}</span></td>
                <td>
                  <Link v-if="m.product_id" :href="`/admin/products/${m.product_id}/edit`" class="link">{{ m.product_name }}</Link>
                  <span v-else>{{ m.product_name }}</span>
                  <span class="sub">{{ m.variant_label }} · {{ m.sku }} · {{ m.warehouse }}</span>
                </td>
                <td>
                  <Link v-if="m.order_id" :href="`/admin/orders/${m.order_id}`" class="link">{{ m.order_number }}</Link>
                  <span v-else-if="m.reference">{{ m.reference }}</span>
                  <span v-else>—</span>
                  <span v-if="m.note" class="sub">{{ m.note }}</span>
                </td>
                <td class="num" :class="{ in: m.physical_change > 0, out: m.physical_change < 0 }">{{ signed(m.physical_change) }}</td>
                <td class="num">{{ signed(m.reserved_change) }}</td>
                <td class="num strong">{{ m.physical_after }}</td>
                <td class="num">{{ m.reserved_after }}</td>
                <td class="nowrap">{{ m.user }}</td>
              </tr>
              <tr v-if="movements.data.length === 0">
                <td colspan="9" class="empty">No stock movements match these filters.</td>
              </tr>
            </tbody>
          </table>
        </div>

        <div v-if="movements.links.length > 3" class="pagination">
          <span>Showing {{ movements.from || 0 }}–{{ movements.to || 0 }} of {{ movements.total }}</span>
          <div class="pages">
            <template v-for="(link, i) in movements.links" :key="i">
              <Link v-if="link.url" :href="link.url" class="page" :class="{ active: link.active }" preserve-scroll v-html="link.label" />
              <span v-else class="page disabled" v-html="link.label" />
            </template>
          </div>
        </div>
      </div>
    </div>
  </AdminLayout>
</template>

<style lang="scss" scoped>
.movements {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.page-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 16px;
  flex-wrap: wrap;

  .back {
    font-size: 13px;
    color: $color-primary-600;
    text-decoration: none;
  }

  h1 {
    margin: 4px 0;
    font-size: 24px;
    color: $color-neutral-900;
  }

  p {
    margin: 0;
    font-size: 14px;
    color: $color-neutral-500;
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
}

.totals {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
  gap: 12px;

  div {
    display: flex;
    flex-direction: column;
    gap: 2px;
    padding: 14px;
    background: #ffffff;
    border: 1px solid $color-neutral-200;
    border-radius: 12px;
  }

  span {
    font-size: 12px;
    color: $color-neutral-500;
    text-transform: uppercase;
    font-weight: 600;
  }

  strong {
    font-size: 22px;
    color: $color-neutral-900;
  }

  .in {
    color: #15803d;
  }

  .out {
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
  align-items: center;

  .input {
    padding: 8px 10px;
    border: 1px solid $color-neutral-300;
    border-radius: 8px;
    font-size: 14px;
    background: #ffffff;
    min-width: 0;
  }

  .grow {
    flex: 1 1 220px;
  }

  .date {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 13px;
    color: $color-neutral-600;
  }

  .btn-apply,
  .btn-reset {
    padding: 8px 14px;
    border-radius: 8px;
    font-weight: 600;
    font-size: 14px;
    cursor: pointer;
  }

  .btn-apply {
    border: none;
    background: $color-neutral-800;
    color: #ffffff;
  }

  .btn-reset {
    border: 1px solid $color-neutral-300;
    background: #ffffff;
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
    padding: 11px 12px;
    background: $color-neutral-50;
    color: $color-neutral-600;
    font-size: 12px;
    text-transform: uppercase;
    border-bottom: 1px solid $color-neutral-200;
    white-space: nowrap;
  }

  td {
    padding: 11px 12px;
    border-bottom: 1px solid $color-neutral-100;
    vertical-align: top;
    color: $color-neutral-800;
  }

  .num {
    text-align: right;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
  }

  .in {
    color: #15803d;
    font-weight: 700;
  }

  .out {
    color: #b91c1c;
    font-weight: 700;
  }

  .strong {
    font-weight: 700;
  }

  .nowrap {
    white-space: nowrap;
  }

  .sub {
    display: block;
    font-size: 12px;
    color: $color-neutral-500;
    margin-top: 2px;
  }

  .link {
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

.type {
  display: inline-block;
  padding: 3px 9px;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 700;
  white-space: nowrap;
  background: $color-neutral-100;
  color: $color-neutral-700;

  &.type-received,
  &.type-returned {
    background: #dcfce7;
    color: #166534;
  }

  &.type-shipped {
    background: #dbeafe;
    color: #1e40af;
  }

  &.type-reserved {
    background: #fef3c7;
    color: #92400e;
  }

  &.type-adjustment,
  &.type-stock_set {
    background: #ede9fe;
    color: #5b21b6;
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
