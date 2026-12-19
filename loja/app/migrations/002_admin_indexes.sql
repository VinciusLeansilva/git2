-- Índices usados pelo painel (clientes, painel de vendas e relatórios).
ALTER TABLE orders
  ADD KEY idx_orders_customer (customer_id),
  ADD KEY idx_orders_paid (paid_at);

ALTER TABLE reviews
  ADD KEY idx_reviews_status (status, created_at),
  ADD KEY idx_reviews_email (email);

ALTER TABLE newsletter_subscribers
  ADD KEY idx_newsletter_active (unsubscribed_at, created_at);
