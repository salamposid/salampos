import { apiClient } from './apiClient';

export interface SupplierItem {
  id: number;
  code: string;
  name: string;
  company_name?: string;
  phone?: string;
  email?: string;
  address?: string;
  payment_terms_days: number;
  credit_limit: number;
  is_active: boolean;
}

export interface PurchaseOrderItemData {
  id?: number;
  product_variant_id: number;
  variant?: {
    id: number;
    sku: string;
    variant_name?: string;
    product?: {
      id: number;
      name: string;
    };
  };
  unit_id?: number | null;
  unit?: {
    id: number;
    symbol: string;
    name: string;
  };
  ordered_qty: number;
  received_qty?: number;
  unit_price: number;
  subtotal?: number;
  total?: number;
}

export interface PurchaseOrderRecord {
  id: number;
  po_number: string;
  po_date: string;
  expected_delivery_date?: string;
  supplier_id: number;
  supplier?: SupplierItem;
  subtotal: number;
  discount_amount: number;
  tax_amount: number;
  total_amount: number;
  status: 'draft' | 'pending' | 'approved' | 'partially_received' | 'fully_received' | 'cancelled';
  notes?: string;
  items: PurchaseOrderItemData[];
  created_at: string;
}

export interface GoodsReceiptRecord {
  id: number;
  receipt_number: string;
  receipt_date: string;
  delivery_order_number?: string;
  supplier_id: number;
  supplier?: SupplierItem;
  warehouse_id: number;
  warehouse?: {
    id: number;
    warehouse_name: string;
    warehouse_code: string;
  };
  purchase_order_id: number;
  purchase_order?: {
    id: number;
    po_number: string;
  };
  status: string;
  notes?: string;
  items: Array<{
    id: number;
    product_variant_id: number;
    variant?: {
      sku: string;
      variant_name?: string;
      product?: {
        name: string;
      };
    };
    received_qty: number;
    accepted_qty: number;
    rejected_qty: number;
    unit_cost: number;
    total_cost: number;
  }>;
  created_at: string;
}

export interface SupplierInvoiceRecord {
  id: number;
  invoice_number: string;
  supplier_invoice_number: string;
  invoice_date: string;
  due_date: string;
  supplier_id: number;
  supplier?: SupplierItem;
  purchase_order_id?: number;
  purchase_order?: {
    id: number;
    po_number: string;
  };
  subtotal: number;
  discount_amount: number;
  tax_amount: number;
  total_amount: number;
  paid_amount: number;
  outstanding_amount: number;
  status: 'draft' | 'unpaid' | 'partially_paid' | 'paid' | 'cancelled';
  notes?: string;
  payable?: {
    id: number;
    payable_number: string;
    remaining_amount: number;
    status: string;
  };
  items?: Array<{
    id: number;
    product_variant_id: number;
    variant?: {
      sku: string;
      variant_name?: string;
      product?: {
        name: string;
      };
    };
    quantity: number;
    unit_price: number;
    discount_amount: number;
    tax_amount: number;
    total: number;
  }>;
  created_at: string;
}

export const procurementService = {
  async getSuppliers(search?: string, includeInactive = false): Promise<SupplierItem[]> {
    const res: any = await apiClient.get('/procurement/suppliers', {
      params: { q: search, include_inactive: includeInactive ? 1 : undefined },
    });
    const data = res.data?.data || res.data || [];
    return Array.isArray(data) ? data : data.data || [];
  },

  async getSupplierDetail(id: number): Promise<{
    supplier: SupplierItem;
    summary: {
      total_orders: number;
      total_ordered_amount: number;
      total_invoices: number;
      outstanding_amount: number;
      can_hard_delete: boolean;
    };
    recent_orders: Array<{ id: number; po_number: string; po_date: string; total_amount: number; status: string }>;
    recent_invoices: Array<{
      id: number;
      invoice_number: string;
      supplier_invoice_number: string;
      invoice_date: string;
      due_date: string;
      total_amount: number;
      outstanding_amount: number;
      status: string;
    }>;
  }> {
    const res: any = await apiClient.get(`/procurement/suppliers/${id}`);
    return res.data?.data || res.data;
  },

  async createSupplier(payload: {
    name: string;
    company_name?: string;
    code?: string;
    phone?: string;
    email?: string;
    address?: string;
    payment_terms_days?: number;
    credit_limit?: number;
  }): Promise<SupplierItem> {
    const res: any = await apiClient.post('/procurement/suppliers', payload);
    return res.data?.data || res.data;
  },

  async updateSupplier(
    id: number,
    payload: {
      name: string;
      company_name?: string;
      code?: string;
      phone?: string;
      email?: string;
      address?: string;
      payment_terms_days?: number;
      credit_limit?: number;
    }
  ): Promise<SupplierItem> {
    const res: any = await apiClient.put(`/procurement/suppliers/${id}`, payload);
    return res.data?.data || res.data;
  },

  async toggleSupplierStatus(id: number): Promise<SupplierItem> {
    const res: any = await apiClient.post(`/procurement/suppliers/${id}/toggle-status`);
    return res.data?.data || res.data;
  },

  async deleteSupplier(id: number): Promise<void> {
    await apiClient.delete(`/procurement/suppliers/${id}`);
  },

  async getPurchaseOrders(): Promise<PurchaseOrderRecord[]> {
    const res: any = await apiClient.get('/procurement/orders');
    const data = res.data?.data || res.data || [];
    return Array.isArray(data) ? data : data.data || [];
  },

  async getPurchaseOrder(id: number): Promise<PurchaseOrderRecord> {
    const res: any = await apiClient.get(`/procurement/orders/${id}`);
    return res.data?.data || res.data;
  },

  async createPurchaseOrder(payload: {
    supplier_id: number;
    expected_delivery_date?: string;
    notes?: string;
    items: Array<{
      product_variant_id: number;
      unit_id?: number | null;
      ordered_qty: number;
      unit_price: number;
    }>;
  }): Promise<PurchaseOrderRecord> {
    const res: any = await apiClient.post('/procurement/orders', payload);
    return res.data?.data || res.data;
  },

  async getGoodsReceipts(): Promise<GoodsReceiptRecord[]> {
    const res: any = await apiClient.get('/procurement/receipts');
    const data = res.data?.data || res.data || [];
    return Array.isArray(data) ? data : data.data || [];
  },

  async receiveGoods(payload: {
    purchase_order_id: number;
    warehouse_id: number;
    delivery_order_number?: string;
    notes?: string;
    landed_cost?: number;
    items: Array<{
      purchase_order_item_id: number;
      received_qty: number;
      rejected_qty?: number;
      unit_cost?: number;
    }>;
  }): Promise<GoodsReceiptRecord> {
    const res: any = await apiClient.post('/procurement/receipts', payload);
    return res.data?.data || res.data;
  },

  async getSupplierInvoices(params?: { supplier_id?: number; status?: string; q?: string }): Promise<SupplierInvoiceRecord[]> {
    const res: any = await apiClient.get('/procurement/invoices', { params });
    const data = res.data?.data || res.data || [];
    return Array.isArray(data) ? data : data.data || [];
  },

  async getSupplierInvoice(id: number): Promise<SupplierInvoiceRecord> {
    const res: any = await apiClient.get(`/procurement/invoices/${id}`);
    return res.data?.data || res.data;
  },

  async createSupplierInvoice(payload: {
    supplier_id: number;
    supplier_invoice_number: string;
    invoice_date: string;
    due_date: string;
    purchase_order_id?: number;
    goods_receipt_ids?: number[];
    discount_amount?: number;
    tax_amount?: number;
    notes?: string;
    items: Array<{
      goods_receipt_item_id?: number;
      product_variant_id?: number;
      quantity: number;
      unit_price: number;
      discount_amount?: number;
      tax_rate?: number;
    }>;
  }): Promise<SupplierInvoiceRecord> {
    const res: any = await apiClient.post('/procurement/invoices', payload);
    return res.data?.data || res.data;
  },

  async recordLandedCost(goodsReceiptId: number, payload: {
    cost_type: string;
    cost_name: string;
    amount: number;
    allocation_method?: string;
  }): Promise<any> {
    const res: any = await apiClient.post(`/procurement/receipts/${goodsReceiptId}/landed-costs`, payload);
    return res.data?.data || res.data;
  },
};
