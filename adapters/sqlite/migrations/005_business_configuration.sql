-- Tenant-scoped reusable service, staff, and recurring schedule configuration.
CREATE TABLE service_catalog (
 tenant_id TEXT NOT NULL,id TEXT NOT NULL,name TEXT NOT NULL CHECK(length(trim(name))>0),
 duration_seconds INTEGER NOT NULL CHECK(duration_seconds>0),base_price_minor INTEGER NOT NULL CHECK(base_price_minor>=0),
 currency TEXT NOT NULL CHECK(currency GLOB '[A-Z][A-Z][A-Z]'),buffer_seconds INTEGER NOT NULL DEFAULT 0 CHECK(buffer_seconds>=0),
 active INTEGER NOT NULL DEFAULT 1 CHECK(active IN (0,1)),PRIMARY KEY(tenant_id,id),FOREIGN KEY(tenant_id) REFERENCES tenants(id),
 CHECK(duration_seconds<=9223372036854775807-buffer_seconds)
);
CREATE INDEX service_catalog_tenant_active_name ON service_catalog(tenant_id,active,name);
CREATE TABLE staff_members(tenant_id TEXT NOT NULL,id TEXT NOT NULL,name TEXT NOT NULL CHECK(length(trim(name))>0),active INTEGER NOT NULL DEFAULT 1 CHECK(active IN (0,1)),PRIMARY KEY(tenant_id,id),FOREIGN KEY(tenant_id) REFERENCES tenants(id));
CREATE INDEX staff_members_tenant_active_name ON staff_members(tenant_id,active,name);
CREATE TABLE tenant_business_hours(tenant_id TEXT PRIMARY KEY NOT NULL,timezone TEXT NOT NULL CHECK(length(trim(timezone))>0),FOREIGN KEY(tenant_id) REFERENCES tenants(id));
CREATE TABLE tenant_business_hour_windows(tenant_id TEXT NOT NULL,weekday INTEGER NOT NULL CHECK(weekday BETWEEN 1 AND 7),position INTEGER NOT NULL CHECK(position>=0),start_time TEXT NOT NULL,end_time TEXT NOT NULL,PRIMARY KEY(tenant_id,weekday,position),FOREIGN KEY(tenant_id) REFERENCES tenant_business_hours(tenant_id) ON DELETE CASCADE,CHECK((start_time GLOB '[01][0-9]:[0-5][0-9]' OR start_time GLOB '2[0-3]:[0-5][0-9]') AND (end_time GLOB '[01][0-9]:[0-5][0-9]' OR end_time GLOB '2[0-3]:[0-5][0-9]') AND start_time<end_time));
CREATE TABLE staff_schedules(tenant_id TEXT NOT NULL,staff_id TEXT NOT NULL,timezone TEXT NOT NULL CHECK(length(trim(timezone))>0),PRIMARY KEY(tenant_id,staff_id),FOREIGN KEY(tenant_id,staff_id) REFERENCES staff_members(tenant_id,id) ON DELETE CASCADE);
CREATE TABLE staff_schedule_windows(tenant_id TEXT NOT NULL,staff_id TEXT NOT NULL,weekday INTEGER NOT NULL CHECK(weekday BETWEEN 1 AND 7),position INTEGER NOT NULL CHECK(position>=0),start_time TEXT NOT NULL,end_time TEXT NOT NULL,PRIMARY KEY(tenant_id,staff_id,weekday,position),FOREIGN KEY(tenant_id,staff_id) REFERENCES staff_schedules(tenant_id,staff_id) ON DELETE CASCADE,CHECK((start_time GLOB '[01][0-9]:[0-5][0-9]' OR start_time GLOB '2[0-3]:[0-5][0-9]') AND (end_time GLOB '[01][0-9]:[0-5][0-9]' OR end_time GLOB '2[0-3]:[0-5][0-9]') AND start_time<end_time));
CREATE INDEX staff_schedule_windows_lookup ON staff_schedule_windows(tenant_id,staff_id,weekday);
CREATE TRIGGER tenant_business_hours_no_overlap_insert BEFORE INSERT ON tenant_business_hour_windows WHEN EXISTS(SELECT 1 FROM tenant_business_hour_windows e WHERE e.tenant_id=NEW.tenant_id AND e.weekday=NEW.weekday AND NEW.start_time<e.end_time AND NEW.end_time>e.start_time) BEGIN SELECT RAISE(ABORT,'tenant_business_hours_overlap'); END;
CREATE TRIGGER staff_schedule_windows_no_overlap_insert BEFORE INSERT ON staff_schedule_windows WHEN EXISTS(SELECT 1 FROM staff_schedule_windows e WHERE e.tenant_id=NEW.tenant_id AND e.staff_id=NEW.staff_id AND e.weekday=NEW.weekday AND NEW.start_time<e.end_time AND NEW.end_time>e.start_time) BEGIN SELECT RAISE(ABORT,'staff_schedule_overlap'); END;
