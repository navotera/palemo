-- Configurable role × permission matrix (per tenant). Rows are OVERRIDES of the
-- code defaults; a missing row means "use the default for that role". Admin is always
-- allowed and is never stored here (cannot be locked out).

CREATE TABLE role_permissions (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    tenant_id uuid NOT NULL REFERENCES tenants(id),
    role text NOT NULL CHECK (role IN ('manager','supervisor','staff')),
    permission_key text NOT NULL,
    allowed boolean NOT NULL,
    updated_by uuid REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (tenant_id, role, permission_key)
);
CREATE INDEX role_permissions_tenant_id_idx ON role_permissions (tenant_id);
