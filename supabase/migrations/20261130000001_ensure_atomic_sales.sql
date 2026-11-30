begin;

alter table public.sales
    add column if not exists client_sale_key text;

update public.sales
   set client_sale_key = left(
       substring(notes from '^ai_dup_([^|[:space:]]+)'),
       80
   )
 where client_sale_key is null
   and notes ~ '^ai_dup_[^|[:space:]]+';

update public.sales
   set client_sale_key = left(btrim(client_sale_key), 80)
 where client_sale_key is not null;

update public.sales
   set client_sale_key = null
 where client_sale_key is not null
   and (client_sale_key = '' or client_sale_key ~ '[[:space:]|]');

with ranked as (
    select id,
           row_number() over (
               partition by seller_id, client_sale_key
               order by created_at, id
           ) as duplicate_rank
      from public.sales
     where client_sale_key is not null
)
update public.sales s
   set client_sale_key = null
  from ranked r
 where s.id = r.id
   and r.duplicate_rank > 1;

alter table public.sales
    drop constraint if exists sales_client_sale_key_length;
alter table public.sales
    add constraint sales_client_sale_key_length
    check (client_sale_key is null or char_length(client_sale_key) between 1 and 80);

create unique index if not exists sales_seller_client_sale_key_unique
    on public.sales (seller_id, client_sale_key)
    where client_sale_key is not null;

create or replace function public.sales_set_client_sale_key()
returns trigger
language plpgsql
security definer
set search_path = public
as $$
declare
    v_marker text;
begin
    if tg_op = 'INSERT'
       and nullif(btrim(coalesce(new.client_sale_key, '')), '') is null
       and new.notes ~ '^ai_dup_[^|[:space:]]+' then
        new.client_sale_key := substring(new.notes from '^ai_dup_([^|[:space:]]+)');
    end if;

    if new.client_sale_key is not null then
        new.client_sale_key := btrim(new.client_sale_key);
        if new.client_sale_key = '' then
            new.client_sale_key := null;
        elsif char_length(new.client_sale_key) > 80 then
            raise exception 'Client sale key is too long';
        elsif new.client_sale_key ~ '[[:space:]|]' then
            raise exception 'Client sale key contains invalid characters';
        end if;
    end if;

    if new.client_sale_key is not null then
        v_marker := substring(coalesce(new.notes, '') from '^ai_dup_([^|[:space:]]+)');
        if v_marker is not null and v_marker <> new.client_sale_key then
            raise exception 'Client sale key does not match the sale notes marker';
        end if;
        if v_marker is null then
            new.notes := 'ai_dup_' || new.client_sale_key ||
                case when nullif(btrim(coalesce(new.notes, '')), '') is not null
                     then ' | ' || new.notes
                     else ''
                end;
        end if;
    end if;

    return new;
end;
$$;

drop trigger if exists sales_set_client_sale_key_trigger on public.sales;
create trigger sales_set_client_sale_key_trigger
before insert or update of client_sale_key, notes on public.sales
for each row execute function public.sales_set_client_sale_key();

-- Replace the shared sale writer so manual, AI and scanner sales all reject
-- fractional/negative quantities and use the same rounded line totals.
create or replace function public.create_pos_sale(
    p_sale_id uuid,
    p_seller_id uuid,
    p_business_id uuid,
    p_branch_id uuid,
    p_invoice_number text,
    p_customer_id uuid,
    p_sale_date date,
    p_payment_method text,
    p_notes text,
    p_items jsonb
) returns jsonb
language plpgsql
security definer
set search_path = public
as $$
declare
    v_product_id uuid;
    v_product record;
    v_item jsonb;
    v_alloc jsonb;
    v_fridge_id uuid;
    v_stock record;
    v_qty numeric;
    v_price numeric;
    v_line_total numeric;
    v_alloc_qty numeric;
    v_alloc_total numeric;
    v_pre_inside numeric;
    v_outside_need numeric;
    v_total_amount numeric := 0;
    v_sale_item_id uuid;
    v_sale_id uuid := coalesce(p_sale_id, gen_random_uuid());
    v_item_count integer := 0;
    v_sale public.sales%rowtype;
    v_seller public.users%rowtype;
    v_business public.businesses%rowtype;
    v_seen_sources text[] := '{}'::text[];
    v_source text;
begin
    if p_items is null or jsonb_typeof(p_items) <> 'array' or jsonb_array_length(p_items) = 0 then
        raise exception 'Bidhaa za kuuza zinahitajika';
    end if;
    if p_seller_id is null or p_business_id is null then
        raise exception 'Muuzaji na biashara vinahitajika';
    end if;

    select * into v_seller
      from public.users
     where id = p_seller_id
       and status = 'approved';
    if not found then
        raise exception 'Muuzaji hakupatikana au haijaidhinishwa';
    end if;

    select * into v_business
      from public.businesses
     where id = p_business_id;
    if not found then
        raise exception 'Biashara haipatikani';
    end if;
    if v_seller.business_id is distinct from p_business_id
       and lower(btrim(coalesce(v_seller.business_name, ''))) <>
           lower(btrim(coalesce(v_business.business_name, ''))) then
        raise exception 'Huna ruhusa ya kuuza bidhaa za biashara hii';
    end if;

    if exists (select 1 from public.sales where id = v_sale_id) then
        raise exception 'Mauzo haya yameshahifadhiwa tayari';
    end if;

    for v_item in select * from jsonb_array_elements(p_items)
    loop
        if nullif(v_item->>'product_id', '') is null then
            raise exception 'Bidhaa ya kuuza haipatikani';
        end if;
        v_qty := (v_item->>'quantity')::numeric;
        v_price := (v_item->>'unit_price')::numeric;
        if v_qty is null or v_qty <= 0 or v_qty <> trunc(v_qty) then
            raise exception 'Kiasi cha bidhaa kinapaswa kuwa nambari nzima kubwa kuliko sifuri';
        end if;
        if v_price is null or v_price <= 0 or v_price::text in ('NaN', 'Infinity', '-Infinity') then
            raise exception 'Bei ya bidhaa si sahihi';
        end if;

        if v_item ? 'allocations' then
            if jsonb_typeof(v_item->'allocations') <> 'array' then
                raise exception 'Mgawanyo wa vyanzo si sahihi';
            end if;
            select coalesce(sum((a->>'quantity')::numeric), 0)
              into v_alloc_total
              from jsonb_array_elements(v_item->'allocations') a;
            if abs(v_alloc_total - v_qty) > 0.0005 then
                raise exception 'Mgawanyo wa vyanzo haujakamilika';
            end if;

            v_seen_sources := '{}'::text[];
            for v_alloc in select * from jsonb_array_elements(v_item->'allocations')
            loop
                v_alloc_qty := (v_alloc->>'quantity')::numeric;
                if v_alloc_qty is null or v_alloc_qty <= 0 or v_alloc_qty <> trunc(v_alloc_qty) then
                    raise exception 'Kiasi cha mgawanyo kinapaswa kuwa nambari nzima kubwa kuliko sifuri';
                end if;
                v_fridge_id := nullif(v_alloc->>'fridge_id', '')::uuid;
                v_source := coalesce(v_fridge_id::text, 'outside');
                if v_source = any(v_seen_sources) then
                    raise exception 'Chanzo cha bidhaa kimeorodheshwa zaidi ya mara moja';
                end if;
                v_seen_sources := array_append(v_seen_sources, v_source);
            end loop;
        end if;
    end loop;

    for v_product_id in
        select distinct (x->>'product_id')::uuid
          from jsonb_array_elements(p_items) x
         order by 1
    loop
        select * into v_product
          from public.products
         where id = v_product_id
         for update;
        if not found then
            raise exception 'Bidhaa haipo kwenye mfumo';
        end if;
        if coalesce(v_product.is_active, true) = false then
            raise exception 'Bidhaa % haipatikani', v_product.name;
        end if;
        if p_branch_id is not null and v_product.branch_id is distinct from p_branch_id then
            raise exception 'Bidhaa % ni ya tawi lingine', v_product.name;
        end if;

        select coalesce(sum((x->>'quantity')::numeric), 0)
          into v_qty
          from jsonb_array_elements(p_items) x
         where (x->>'product_id')::uuid = v_product_id;
        if coalesce(v_product.stock, 0) < v_qty then
            raise exception 'Stock haitoshi kwa % (inapatikana %)', v_product.name, v_product.stock;
        end if;

        select coalesce(sum(
                   case
                     when x ? 'allocations' then
                        (select coalesce(sum(
                                    case
                                      when nullif(a->>'fridge_id', '') is null then (a->>'quantity')::numeric
                                      else 0
                                    end
                                ), 0)
                           from jsonb_array_elements(x->'allocations') a)
                     else (x->>'quantity')::numeric
                   end
               ), 0)
          into v_outside_need
          from jsonb_array_elements(p_items) x
         where (x->>'product_id')::uuid = v_product_id;

        select coalesce(sum(fs.quantity), 0)
          into v_pre_inside
          from public.fridge_stock fs
          join public.fridges f on f.id = fs.fridge_id
         where fs.product_id = v_product_id
           and fs.business_id = p_business_id
           and (fs.branch_id is not distinct from p_branch_id)
           and f.status = 'active';

        if v_outside_need > (coalesce(v_product.stock, 0) - v_pre_inside) then
            raise exception 'Stock ya nje haitoshi kwa % (inapatikana %)',
                v_product.name, (coalesce(v_product.stock, 0) - v_pre_inside);
        end if;
    end loop;

    insert into public.sales (
        id, seller_id, branch_id, customer_id, sale_date, total_amount,
        payment_method, notes, invoice_number, created_at, updated_at
    ) values (
        v_sale_id, p_seller_id, p_branch_id, p_customer_id,
        coalesce(p_sale_date, current_date), 0,
        coalesce(nullif(p_payment_method, ''), 'cash'), p_notes,
        p_invoice_number, now(), now()
    )
    returning * into v_sale;

    for v_item in select * from jsonb_array_elements(p_items)
    loop
        v_product_id := (v_item->>'product_id')::uuid;
        v_qty := (v_item->>'quantity')::numeric;
        v_price := (v_item->>'unit_price')::numeric;
        v_line_total := round(v_qty * v_price, 2);
        v_total_amount := v_total_amount + v_line_total;
        v_sale_item_id := gen_random_uuid();
        v_item_count := v_item_count + 1;

        insert into public.sale_items (
            id, sale_id, product_id, quantity, unit_price, total_price, created_at
        ) values (
            v_sale_item_id, v_sale_id, v_product_id, v_qty, v_price,
            v_line_total, now()
        );

        if v_item ? 'allocations' then
            for v_alloc in select * from jsonb_array_elements(v_item->'allocations')
            loop
                v_alloc_qty := (v_alloc->>'quantity')::numeric;
                v_fridge_id := nullif(v_alloc->>'fridge_id', '')::uuid;

                if v_fridge_id is null then
                    insert into public.sale_item_fridge_allocations (
                        sale_id, sale_item_id, business_id, branch_id, product_id,
                        fridge_id, fridge_name, quantity
                    ) values (
                        v_sale_id, v_sale_item_id, p_business_id, p_branch_id, v_product_id,
                        null, 'Outside', v_alloc_qty
                    );

                    insert into public.fridge_stock_movements (
                        business_id, branch_id, fridge_id, product_id, movement_type,
                        quantity, source_location, destination_location,
                        reference_type, reference_id, reason, created_by
                    ) values (
                        p_business_id, p_branch_id, null, v_product_id, 'sale',
                        v_alloc_qty, 'outside', 'sale',
                        'sale', v_sale_id, 'sale', p_seller_id
                    );
                    continue;
                end if;

                select fs.*, f.name as fridge_name
                  into v_stock
                  from public.fridge_stock fs
                  join public.fridges f on f.id = fs.fridge_id
                 where fs.fridge_id = v_fridge_id
                   and fs.product_id = v_product_id
                   and fs.business_id = p_business_id
                   and (fs.branch_id is not distinct from p_branch_id)
                   and f.status = 'active'
                 for update of fs;
                if not found then
                    raise exception 'Friji haipatikani kwa bidhaa %', v_product.name;
                end if;
                if v_stock.quantity < v_alloc_qty then
                    raise exception 'Stock ya friji % haitoshi kwa % (inapatikana %)',
                        v_stock.fridge_name, v_product.name, v_stock.quantity;
                end if;

                update public.fridge_stock
                   set quantity = quantity - v_alloc_qty,
                       updated_at = now()
                 where id = v_stock.id;

                insert into public.sale_item_fridge_allocations (
                    sale_id, sale_item_id, business_id, branch_id, product_id,
                    fridge_id, fridge_name, quantity
                ) values (
                    v_sale_id, v_sale_item_id, p_business_id, p_branch_id, v_product_id,
                    v_fridge_id, v_stock.fridge_name, v_alloc_qty
                );

                insert into public.fridge_stock_movements (
                    business_id, branch_id, fridge_id, product_id, movement_type,
                    quantity, source_location, destination_location,
                    reference_type, reference_id, reason, created_by
                ) values (
                    p_business_id, p_branch_id, v_fridge_id, v_product_id, 'sale',
                    v_alloc_qty, 'fridge', 'sale',
                    'sale', v_sale_id, 'sale', p_seller_id
                );
            end loop;
        else
            insert into public.sale_item_fridge_allocations (
                sale_id, sale_item_id, business_id, branch_id, product_id,
                fridge_id, fridge_name, quantity
            ) values (
                v_sale_id, v_sale_item_id, p_business_id, p_branch_id, v_product_id,
                null, 'Outside', v_qty
            );

            insert into public.fridge_stock_movements (
                business_id, branch_id, fridge_id, product_id, movement_type,
                quantity, source_location, destination_location,
                reference_type, reference_id, reason, created_by
            ) values (
                p_business_id, p_branch_id, null, v_product_id, 'sale',
                v_qty, 'outside', 'sale',
                'sale', v_sale_id, 'sale', p_seller_id
            );
        end if;
    end loop;

    update public.products p
       set stock = p.stock - agg.qty,
           updated_at = now()
      from (
          select (x->>'product_id')::uuid as product_id,
                 sum((x->>'quantity')::numeric) as qty
            from jsonb_array_elements(p_items) x
           group by 1
      ) agg
     where p.id = agg.product_id;

    if p_customer_id is not null then
        update public.customers
           set total_purchases = coalesce(total_purchases, 0) + v_total_amount,
               purchases_count = coalesce(purchases_count, 0) + 1,
               last_purchase_date = now(),
               updated_at = now()
         where id = p_customer_id;
    end if;

    update public.sales
       set total_amount = v_total_amount,
           updated_at = now()
     where id = v_sale_id
    returning * into v_sale;

    return jsonb_build_object(
        'success', true,
        'sale', to_jsonb(v_sale),
        'invoice_number', p_invoice_number,
        'total_amount', v_total_amount,
        'items_count', v_item_count
    );
end;
$$;

create or replace function public.create_business_sale(
    p_sale_id uuid,
    p_seller_id uuid,
    p_business_id uuid,
    p_branch_id uuid,
    p_invoice_number text,
    p_customer_id uuid,
    p_sale_date date,
    p_payment_method text,
    p_notes text,
    p_items jsonb,
    p_client_sale_key text default null
) returns jsonb
language plpgsql
security definer
set search_path = public
as $$
declare
    v_key text := nullif(btrim(coalesce(p_client_sale_key, '')), '');
    v_notes text := p_notes;
    v_marker text;
    v_sale public.sales%rowtype;
    v_seller public.users%rowtype;
    v_business public.businesses%rowtype;
    v_result jsonb;
    v_stock_updates jsonb;
begin
    if p_seller_id is null or p_business_id is null then
        raise exception 'Muuzaji na biashara vinahitajika';
    end if;

    select * into v_seller
      from public.users
     where id = p_seller_id
       and status = 'approved';
    if not found then
        raise exception 'Muuzaji hakupatikana au haijaidhinishwa';
    end if;
    select * into v_business
      from public.businesses
     where id = p_business_id;
    if not found then
        raise exception 'Biashara haipatikani';
    end if;
    if v_seller.business_id is distinct from p_business_id
       and lower(btrim(coalesce(v_seller.business_name, ''))) <>
           lower(btrim(coalesce(v_business.business_name, ''))) then
        raise exception 'Huna ruhusa ya kuuza bidhaa za biashara hii';
    end if;

    v_marker := substring(coalesce(v_notes, '') from '^ai_dup_([^|[:space:]]+)');
    if v_key is null and v_marker is not null then
        v_key := v_marker;
    end if;
    if v_key is not null then
        if char_length(v_key) > 80 then
            raise exception 'Client sale key is too long';
        end if;
        if v_key ~ '[[:space:]|]' then
            raise exception 'Client sale key contains invalid characters';
        end if;
        if v_marker is not null and v_marker <> v_key then
            raise exception 'Client sale key does not match the sale notes marker';
        end if;
        if v_marker is null then
            v_notes := 'ai_dup_' || v_key ||
                case when nullif(btrim(coalesce(v_notes, '')), '') is not null
                     then ' | ' || v_notes
                     else ''
                end;
        end if;

        perform pg_advisory_xact_lock(
            hashtextextended(p_seller_id::text || ':' || v_key, 0)
        );

        select * into v_sale
          from public.sales
         where seller_id = p_seller_id
           and client_sale_key = v_key
         order by created_at, id
         limit 1;
        if found then
            select coalesce(jsonb_agg(jsonb_build_object(
                       'product_id', p.id,
                       'stock', p.stock
                   ) order by p.id), '[]'::jsonb)
              into v_stock_updates
              from public.products p
              join (
                    select distinct product_id
                      from public.sale_items
                     where sale_id = v_sale.id
              ) sold on sold.product_id = p.id;

            return jsonb_build_object(
                'success', true,
                'duplicate', true,
                'message', 'Mauzo haya yameshahifadhiwa tayari.',
                'sale', to_jsonb(v_sale),
                'sale_id', v_sale.id,
                'invoice_number', v_sale.invoice_number,
                'total_amount', v_sale.total_amount,
                'stock_updates', v_stock_updates
            );
        end if;
    end if;

    v_result := public.create_pos_sale(
        p_sale_id,
        p_seller_id,
        p_business_id,
        p_branch_id,
        p_invoice_number,
        p_customer_id,
        p_sale_date,
        p_payment_method,
        v_notes,
        p_items
    );

    if v_key is not null then
        update public.sales
           set client_sale_key = v_key
         where id = coalesce((v_result->'sale'->>'id')::uuid, p_sale_id);
    end if;

    select * into v_sale
      from public.sales
     where id = coalesce((v_result->'sale'->>'id')::uuid, p_sale_id);

    select coalesce(jsonb_agg(jsonb_build_object(
               'product_id', p.id,
               'stock', p.stock
           ) order by p.id), '[]'::jsonb)
      into v_stock_updates
      from public.products p
      join (
            select distinct product_id
              from public.sale_items
             where sale_id = v_sale.id
      ) sold on sold.product_id = p.id;

    return v_result || jsonb_build_object(
        'duplicate', false,
        'sale', to_jsonb(v_sale),
        'stock_updates', v_stock_updates
    );
end;
$$;

create or replace function public.qr_commit_business_sale(
    p_sale_id uuid,
    p_seller_id uuid,
    p_business_id uuid,
    p_branch_id uuid,
    p_invoice_number text,
    p_customer_id uuid,
    p_sale_date date,
    p_payment_method text,
    p_notes text,
    p_items jsonb,
    p_item_ids uuid[],
    p_client_ref text
) returns jsonb
language plpgsql
security definer
set search_path = public
as $$
declare
    v_key text := nullif(btrim(coalesce(p_client_ref, '')), '');
    v_notes text := p_notes;
    v_marker text;
    v_sale public.sales%rowtype;
    v_seller public.users%rowtype;
    v_business public.businesses%rowtype;
    v_result jsonb;
    v_stock_updates jsonb;
    v_items_sold integer;
begin
    if v_key is null then
        raise exception 'Kumbukumbu ya mauzo inahitajika kabla ya kuthibitisha';
    end if;
    if char_length(v_key) > 80 then
        raise exception 'Client sale key is too long';
    end if;
    if v_key ~ '[[:space:]|]' then
        raise exception 'Client sale key contains invalid characters';
    end if;
    if p_seller_id is null or p_business_id is null then
        raise exception 'Muuzaji na biashara vinahitajika';
    end if;

    select * into v_seller
      from public.users
     where id = p_seller_id
       and status = 'approved';
    if not found then
        raise exception 'Muuzaji hakupatikana au haijaidhinishwa';
    end if;
    select * into v_business
      from public.businesses
     where id = p_business_id;
    if not found then
        raise exception 'Biashara haipatikani';
    end if;
    if v_seller.business_id is distinct from p_business_id
       and lower(btrim(coalesce(v_seller.business_name, ''))) <>
           lower(btrim(coalesce(v_business.business_name, ''))) then
        raise exception 'Huna ruhusa ya kuuza bidhaa za biashara hii';
    end if;

    v_marker := substring(coalesce(v_notes, '') from '^ai_dup_([^|[:space:]]+)');
    if v_marker is not null and v_marker <> v_key then
        raise exception 'Client sale key does not match the sale notes marker';
    end if;
    if v_marker is null then
        v_notes := 'ai_dup_' || v_key ||
            case when nullif(btrim(coalesce(v_notes, '')), '') is not null
                 then ' | ' || v_notes
                 else ''
            end;
    end if;

    perform pg_advisory_xact_lock(
        hashtextextended(p_seller_id::text || ':' || v_key, 0)
    );

    select * into v_sale
      from public.sales
     where seller_id = p_seller_id
       and client_sale_key = v_key
     order by created_at, id
     limit 1;
    if found then
        select count(*) into v_items_sold
          from public.product_items
         where sale_id = v_sale.id
           and status = 'sold';
        select coalesce(jsonb_agg(jsonb_build_object(
                   'product_id', p.id,
                   'stock', p.stock
               ) order by p.id), '[]'::jsonb)
          into v_stock_updates
          from public.products p
          join (
                select distinct product_id
                  from public.sale_items
                 where sale_id = v_sale.id
          ) sold on sold.product_id = p.id;

        return jsonb_build_object(
            'success', true,
            'duplicate', true,
            'message', 'Mauzo haya yameshahifadhiwa tayari.',
            'sale', to_jsonb(v_sale),
            'sale_id', v_sale.id,
            'invoice_number', v_sale.invoice_number,
            'total_amount', v_sale.total_amount,
            'items_sold', v_items_sold,
            'stock_updates', v_stock_updates
        );
    end if;

    v_result := public.qr_commit_sale(
        p_sale_id,
        p_seller_id,
        p_business_id,
        p_branch_id,
        p_invoice_number,
        p_customer_id,
        p_sale_date,
        p_payment_method,
        v_notes,
        p_items,
        p_item_ids,
        p_client_ref
    );

    update public.sales
       set client_sale_key = v_key
     where id = coalesce((v_result->>'sale_id')::uuid, p_sale_id);

    select * into v_sale
      from public.sales
     where id = coalesce((v_result->>'sale_id')::uuid, p_sale_id);

    select coalesce(jsonb_agg(jsonb_build_object(
               'product_id', p.id,
               'stock', p.stock
           ) order by p.id), '[]'::jsonb)
      into v_stock_updates
      from public.products p
      join (
            select distinct product_id
              from public.sale_items
             where sale_id = v_sale.id
      ) sold on sold.product_id = p.id;

    return v_result || jsonb_build_object(
        'duplicate', false,
        'sale', to_jsonb(v_sale),
        'stock_updates', v_stock_updates
    );
end;
$$;

create or replace function public.edit_pos_sale(
    p_sale_id uuid,
    p_seller_id uuid,
    p_business_id uuid,
    p_branch_id uuid,
    p_items jsonb,
    p_notes text default null
) returns jsonb
language plpgsql
security definer
set search_path = public
as $$
declare
    v_sale public.sales%rowtype;
    v_seller public.users%rowtype;
    v_business public.businesses%rowtype;
    v_line public.sale_items%rowtype;
    v_product public.products%rowtype;
    v_alloc record;
    v_stock record;
    v_item jsonb;
    v_product_id uuid;
    v_qty numeric;
    v_new_qty numeric;
    v_price numeric;
    v_delta numeric;
    v_to_return numeric;
    v_to_add numeric;
    v_take numeric;
    v_expected numeric;
    v_inside numeric;
    v_outside numeric;
    v_alloc_total numeric;
    v_outside_by_product jsonb := '{}'::jsonb;
    v_new_total numeric;
    v_total_delta numeric;
    v_stock_updates jsonb;
    v_duplicate_count integer;
begin
    if p_sale_id is null or p_seller_id is null or p_business_id is null then
        raise exception 'Mauzo, muuzaji na biashara vinahitajika';
    end if;
    if p_items is null or jsonb_typeof(p_items) <> 'array' or jsonb_array_length(p_items) = 0 then
        raise exception 'Mabadiliko ya bidhaa yanahitajika';
    end if;

    select * into v_sale
      from public.sales
     where id = p_sale_id
     for update;
    if not found then
        raise exception 'Mauzo hayakupatikana';
    end if;
    if v_sale.seller_id <> p_seller_id then
        raise exception 'Huna ruhusa ya kuhariri mauzo haya';
    end if;
    if p_branch_id is not null and v_sale.branch_id is distinct from p_branch_id then
        raise exception 'Mauzo ni ya tawi lingine';
    end if;

    select * into v_seller
      from public.users
     where id = p_seller_id
       and status = 'approved';
    if not found then
        raise exception 'Muuzaji hakupatikana au haijaidhinishwa';
    end if;
    select * into v_business
      from public.businesses
     where id = p_business_id;
    if not found then
        raise exception 'Biashara haipatikani';
    end if;
    if v_seller.business_id is distinct from p_business_id
       and lower(btrim(coalesce(v_seller.business_name, ''))) <>
           lower(btrim(coalesce(v_business.business_name, ''))) then
        raise exception 'Huna ruhusa ya kuhariri mauzo ya biashara hii';
    end if;

    for v_item in select * from jsonb_array_elements(p_items)
    loop
        if nullif(v_item->>'id', '') is null then
            raise exception 'Kitambulisho cha mstari wa mauzo kinahitajika';
        end if;
        v_qty := (v_item->>'quantity')::numeric;
        v_price := (v_item->>'unit_price')::numeric;
        if v_qty is null or v_qty <= 0 or v_qty <> trunc(v_qty) then
            raise exception 'Kiasi cha bidhaa kinapaswa kuwa nambari nzima kubwa kuliko sifuri';
        end if;
        if v_price is null or v_price <= 0 or v_price::text in ('NaN', 'Infinity', '-Infinity') then
            raise exception 'Bei ya bidhaa si sahihi';
        end if;
    end loop;

    select count(*) into v_duplicate_count
      from (
            select (x->>'id')::uuid as id
              from jsonb_array_elements(p_items) x
             group by 1
            having count(*) > 1
      ) duplicates;
    if v_duplicate_count > 0 then
        raise exception 'Mstari wa mauzo umeorodheshwa zaidi ya mara moja';
    end if;

    for v_item in select * from jsonb_array_elements(p_items)
    loop
        select * into v_line
          from public.sale_items
         where id = (v_item->>'id')::uuid
           and sale_id = p_sale_id
         for update;
        if not found then
            raise exception 'Mstari wa mauzo haupatikani';
        end if;

        v_qty := (v_item->>'quantity')::numeric;
        if abs(v_qty - coalesce(v_line.quantity, 0)) > 0.0005
           and exists (
                select 1
                  from public.product_items i
                 where i.sale_id = p_sale_id
                   and i.product_id = v_line.product_id
                   and i.status = 'sold'
           ) then
            raise exception 'Kiasi cha vipande vilivyoskaniwa hakiwezi kubadilishwa; unaweza kubadilisha bei tu';
        end if;

        if not exists (
            select 1
              from public.sale_item_fridge_allocations a
             where a.sale_item_id = v_line.id
        ) then
            insert into public.sale_item_fridge_allocations (
                sale_id, sale_item_id, business_id, branch_id, product_id,
                fridge_id, fridge_name, quantity
            ) values (
                p_sale_id, v_line.id, p_business_id, v_sale.branch_id, v_line.product_id,
                null, 'Outside', coalesce(v_line.quantity, 0)
            );
        end if;

        select coalesce(sum(a.quantity), 0) into v_alloc_total
          from public.sale_item_fridge_allocations a
         where a.sale_item_id = v_line.id;
        if abs(v_alloc_total - coalesce(v_line.quantity, 0)) > 0.0005 then
            raise exception 'Mgawanyo wa vyanzo vya mauzo haujakamilika';
        end if;
        if exists (
            select 1
              from public.sale_item_fridge_allocations a
             where a.sale_item_id = v_line.id
               and (a.quantity is null or a.quantity <= 0
                    or a.sale_id <> p_sale_id
                    or a.product_id <> v_line.product_id)
        ) then
            raise exception 'Mgawanyo wa vyanzo vya mauzo si sahihi';
        end if;
    end loop;

    for v_product_id in
        select distinct si.product_id
          from public.sale_items si
          join jsonb_array_elements(p_items) x
            on (x->>'id')::uuid = si.id
         where si.sale_id = p_sale_id
         order by 1
    loop
        select * into v_product
          from public.products
         where id = v_product_id
         for update;
        if not found then
            raise exception 'Bidhaa haipatikani';
        end if;
        if v_sale.branch_id is not null
           and v_product.branch_id is distinct from v_sale.branch_id then
            raise exception 'Bidhaa ni ya tawi lingine';
        end if;
        if coalesce(v_product.stock, 0) < 0 then
            raise exception 'Stock ya bidhaa ni hasi kwenye mfumo';
        end if;

        select coalesce(sum((x->>'quantity')::numeric - si.quantity), 0)
          into v_delta
          from jsonb_array_elements(p_items) x
          join public.sale_items si on si.id = (x->>'id')::uuid
         where si.sale_id = p_sale_id
           and si.product_id = v_product_id;
        if v_delta > coalesce(v_product.stock, 0) then
            raise exception 'Stock haitoshi kwa % (inapatikana %)',
                v_product.name, v_product.stock;
        end if;

        select coalesce(sum(fs.quantity), 0)
          into v_inside
          from public.fridge_stock fs
          join public.fridges f on f.id = fs.fridge_id
         where fs.product_id = v_product_id
           and fs.business_id = p_business_id
           and (fs.branch_id is not distinct from v_sale.branch_id)
           and f.status = 'active';

        v_outside := coalesce(v_product.stock, 0) - v_inside;
        if v_outside < -0.0005 then
            raise exception 'Stock ya friji inazidi stock ya biashara kwa bidhaa %', v_product.name;
        end if;
        v_outside_by_product := jsonb_set(
            v_outside_by_product,
            array[v_product_id::text],
            to_jsonb(v_outside),
            true
        );
    end loop;

    for v_item in select * from jsonb_array_elements(p_items)
    loop
        select * into v_line
          from public.sale_items
         where id = (v_item->>'id')::uuid
           and sale_id = p_sale_id;

        v_new_qty := (v_item->>'quantity')::numeric;
        v_to_return := coalesce(v_line.quantity, 0) - v_new_qty;
        if v_to_return <= 0.0005 then
            continue;
        end if;

        for v_alloc in
            select a.*
              from public.sale_item_fridge_allocations a
             where a.sale_item_id = v_line.id
             order by case when a.fridge_id is null then 0 else 1 end,
                      a.fridge_id nulls last, a.id
             for update
        loop
            if v_to_return <= 0.0005 then
                exit;
            end if;
            v_take := least(v_alloc.quantity, v_to_return);
            v_outside := (v_outside_by_product->>v_line.product_id::text)::numeric;

            if v_alloc.fridge_id is null then
                v_outside_by_product := jsonb_set(
                    v_outside_by_product,
                    array[v_line.product_id::text],
                    to_jsonb(v_outside + v_take),
                    true
                );
            else
                select fs.*, f.name as fridge_name
                  into v_stock
                  from public.fridge_stock fs
                  join public.fridges f on f.id = fs.fridge_id
                 where fs.fridge_id = v_alloc.fridge_id
                   and fs.product_id = v_line.product_id
                   and fs.business_id = p_business_id
                   and (fs.branch_id is not distinct from v_sale.branch_id)
                   and f.status = 'active'
                 for update of fs;
                if not found then
                    raise exception 'Friji ya chanzo ya mauzo haipatikani';
                end if;

                update public.fridge_stock
                   set quantity = quantity + v_take,
                       updated_at = now()
                 where id = v_stock.id;
            end if;

            if v_alloc.quantity - v_take <= 0.0005 then
                delete from public.sale_item_fridge_allocations
                 where id = v_alloc.id;
            else
                update public.sale_item_fridge_allocations
                   set quantity = quantity - v_take
                 where id = v_alloc.id;
            end if;

            insert into public.fridge_stock_movements (
                business_id, branch_id, fridge_id, product_id, movement_type,
                quantity, source_location, destination_location,
                reference_type, reference_id, reason, notes, created_by
            ) values (
                p_business_id, v_sale.branch_id, v_alloc.fridge_id, v_line.product_id,
                'adjustment', v_take, 'sale',
                case when v_alloc.fridge_id is null then 'outside' else 'fridge' end,
                'sale', p_sale_id, 'sale_edit_return', 'Sale quantity reduced', p_seller_id
            );

            v_to_return := v_to_return - v_take;
        end loop;

        if v_to_return > 0.0005 then
            raise exception 'Mgawanyo wa vyanzo vya mauzo haujakamilika';
        end if;
        v_expected := least(coalesce(v_line.quantity, 0), v_new_qty);
        select coalesce(sum(a.quantity), 0) into v_alloc_total
          from public.sale_item_fridge_allocations a
         where a.sale_item_id = v_line.id;
        if abs(v_alloc_total - v_expected) > 0.0005 then
            raise exception 'Mgawanyo wa vyanzo vya mauzo haujakamilika baada ya kurudisha bidhaa';
        end if;
    end loop;

    for v_item in select * from jsonb_array_elements(p_items)
    loop
        select * into v_line
          from public.sale_items
         where id = (v_item->>'id')::uuid
           and sale_id = p_sale_id;

        v_new_qty := (v_item->>'quantity')::numeric;
        v_to_add := v_new_qty - coalesce(v_line.quantity, 0);
        if v_to_add <= 0.0005 then
            continue;
        end if;

        select * into v_product
          from public.products
         where id = v_line.product_id;
        if coalesce(v_product.is_active, true) = false then
            raise exception 'Bidhaa % haipatikani', v_product.name;
        end if;

        for v_alloc in
            select a.*
              from public.sale_item_fridge_allocations a
             where a.sale_item_id = v_line.id
               and a.fridge_id is not null
             order by a.fridge_id, a.id
             for update
        loop
            if v_to_add <= 0.0005 then
                exit;
            end if;

            select fs.*, f.name as fridge_name
              into v_stock
              from public.fridge_stock fs
              join public.fridges f on f.id = fs.fridge_id
             where fs.fridge_id = v_alloc.fridge_id
               and fs.product_id = v_line.product_id
               and fs.business_id = p_business_id
               and (fs.branch_id is not distinct from v_sale.branch_id)
               and f.status = 'active'
             for update of fs;
            if not found then
                raise exception 'Friji ya chanzo ya mauzo haipatikani';
            end if;
            if coalesce(v_stock.quantity, 0) <= 0 then
                continue;
            end if;

            v_take := least(v_stock.quantity, v_to_add);
            update public.fridge_stock
               set quantity = quantity - v_take,
                   updated_at = now()
             where id = v_stock.id;
            update public.sale_item_fridge_allocations
               set quantity = quantity + v_take
             where id = v_alloc.id;

            insert into public.fridge_stock_movements (
                business_id, branch_id, fridge_id, product_id, movement_type,
                quantity, source_location, destination_location,
                reference_type, reference_id, reason, notes, created_by
            ) values (
                p_business_id, v_sale.branch_id, v_alloc.fridge_id, v_line.product_id,
                'adjustment', v_take, 'fridge', 'sale',
                'sale', p_sale_id, 'sale_edit_increase', 'Sale quantity increased', p_seller_id
            );
            v_to_add := v_to_add - v_take;
        end loop;

        for v_stock in
            select fs.*, f.name as fridge_name
              from public.fridge_stock fs
              join public.fridges f on f.id = fs.fridge_id
             where fs.product_id = v_line.product_id
               and fs.business_id = p_business_id
               and (fs.branch_id is not distinct from v_sale.branch_id)
               and f.status = 'active'
               and fs.quantity > 0
             order by fs.fridge_id
             for update of fs
        loop
            if v_to_add <= 0.0005 then
                exit;
            end if;

            v_take := least(v_stock.quantity, v_to_add);
            update public.fridge_stock
               set quantity = quantity - v_take,
                   updated_at = now()
             where id = v_stock.id;

            select * into v_alloc
              from public.sale_item_fridge_allocations a
             where a.sale_item_id = v_line.id
               and a.fridge_id = v_stock.fridge_id
             order by a.id
             limit 1
             for update;
            if found then
                update public.sale_item_fridge_allocations
                   set quantity = quantity + v_take
                 where id = v_alloc.id;
            else
                insert into public.sale_item_fridge_allocations (
                    sale_id, sale_item_id, business_id, branch_id, product_id,
                    fridge_id, fridge_name, quantity
                ) values (
                    p_sale_id, v_line.id, p_business_id, v_sale.branch_id, v_line.product_id,
                    v_stock.fridge_id, v_stock.fridge_name, v_take
                );
            end if;

            insert into public.fridge_stock_movements (
                business_id, branch_id, fridge_id, product_id, movement_type,
                quantity, source_location, destination_location,
                reference_type, reference_id, reason, notes, created_by
            ) values (
                p_business_id, v_sale.branch_id, v_stock.fridge_id, v_line.product_id,
                'adjustment', v_take, 'fridge', 'sale',
                'sale', p_sale_id, 'sale_edit_increase', 'Sale quantity increased', p_seller_id
            );
            v_to_add := v_to_add - v_take;
        end loop;

        if v_to_add > 0.0005 then
            v_outside := (v_outside_by_product->>v_line.product_id::text)::numeric;
            if v_outside + 0.0005 < v_to_add then
                raise exception 'Stock ya nje haitoshi kwa % (inapatikana %)',
                    v_product.name, greatest(v_outside, 0);
            end if;

            select * into v_alloc
              from public.sale_item_fridge_allocations a
             where a.sale_item_id = v_line.id
               and a.fridge_id is null
             order by a.id
             limit 1
             for update;
            if found then
                update public.sale_item_fridge_allocations
                   set quantity = quantity + v_to_add
                 where id = v_alloc.id;
            else
                insert into public.sale_item_fridge_allocations (
                    sale_id, sale_item_id, business_id, branch_id, product_id,
                    fridge_id, fridge_name, quantity
                ) values (
                    p_sale_id, v_line.id, p_business_id, v_sale.branch_id, v_line.product_id,
                    null, 'Outside', v_to_add
                );
            end if;

            v_outside_by_product := jsonb_set(
                v_outside_by_product,
                array[v_line.product_id::text],
                to_jsonb(v_outside - v_to_add),
                true
            );

            insert into public.fridge_stock_movements (
                business_id, branch_id, fridge_id, product_id, movement_type,
                quantity, source_location, destination_location,
                reference_type, reference_id, reason, notes, created_by
            ) values (
                p_business_id, v_sale.branch_id, null, v_line.product_id,
                'adjustment', v_to_add, 'outside', 'sale',
                'sale', p_sale_id, 'sale_edit_increase', 'Sale quantity increased', p_seller_id
            );
        end if;

        select coalesce(sum(a.quantity), 0) into v_alloc_total
          from public.sale_item_fridge_allocations a
         where a.sale_item_id = v_line.id;
        if abs(v_alloc_total - v_new_qty) > 0.0005 then
            raise exception 'Mgawanyo wa vyanzo vya mauzo haujakamilika';
        end if;
    end loop;

    update public.products p
       set stock = p.stock - agg.delta,
           updated_at = now()
      from (
            select si.product_id,
                   sum((x->>'quantity')::numeric - si.quantity) as delta
              from jsonb_array_elements(p_items) x
              join public.sale_items si on si.id = (x->>'id')::uuid
             where si.sale_id = p_sale_id
             group by si.product_id
      ) agg
     where p.id = agg.product_id
       and abs(agg.delta) > 0.0005;

    update public.sale_items si
       set quantity = (x->>'quantity')::numeric,
           unit_price = (x->>'unit_price')::numeric,
           total_price = round((x->>'quantity')::numeric * (x->>'unit_price')::numeric, 2)
      from jsonb_array_elements(p_items) x
     where si.id = (x->>'id')::uuid
       and si.sale_id = p_sale_id;

    select coalesce(sum(total_price), 0)
      into v_new_total
      from public.sale_items
     where sale_id = p_sale_id;
    v_total_delta := v_new_total - coalesce(v_sale.total_amount, 0);

    update public.sales
       set total_amount = v_new_total,
           notes = coalesce(p_notes, notes),
           updated_at = now()
     where id = p_sale_id
    returning * into v_sale;

    if v_sale.customer_id is not null and abs(v_total_delta) > 0.0005 then
        update public.customers
           set total_purchases = coalesce(total_purchases, 0) + v_total_delta,
               updated_at = now()
         where id = v_sale.customer_id;
    end if;

    select coalesce(jsonb_agg(jsonb_build_object(
               'product_id', p.id,
               'stock', p.stock
           ) order by p.id), '[]'::jsonb)
      into v_stock_updates
      from public.products p
      join (
            select distinct si.product_id
              from public.sale_items si
              join jsonb_array_elements(p_items) x
                on (x->>'id')::uuid = si.id
             where si.sale_id = p_sale_id
      ) changed on changed.product_id = p.id;

    return jsonb_build_object(
        'success', true,
        'sale', to_jsonb(v_sale),
        'sale_id', v_sale.id,
        'total_amount', v_new_total,
        'stock_updates', v_stock_updates
    );
end;
$$;

revoke all on function public.sales_set_client_sale_key() from public, anon, authenticated;
revoke all on function public.create_pos_sale(uuid, uuid, uuid, uuid, text, uuid, date, text, text, jsonb) from public, anon, authenticated;
revoke all on function public.create_business_sale(uuid, uuid, uuid, uuid, text, uuid, date, text, text, jsonb, text) from public, anon, authenticated;
revoke all on function public.qr_commit_business_sale(uuid, uuid, uuid, uuid, text, uuid, date, text, text, jsonb, uuid[], text) from public, anon, authenticated;
revoke all on function public.edit_pos_sale(uuid, uuid, uuid, uuid, jsonb, text) from public, anon, authenticated;

grant execute on function public.create_pos_sale(uuid, uuid, uuid, uuid, text, uuid, date, text, text, jsonb) to service_role;
grant execute on function public.create_business_sale(uuid, uuid, uuid, uuid, text, uuid, date, text, text, jsonb, text) to service_role;
grant execute on function public.qr_commit_business_sale(uuid, uuid, uuid, uuid, text, uuid, date, text, text, jsonb, uuid[], text) to service_role;
grant execute on function public.edit_pos_sale(uuid, uuid, uuid, uuid, jsonb, text) to service_role;

commit;
