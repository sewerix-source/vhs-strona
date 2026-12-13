-- =====================================================================
--  VHS – konfiguracja bazy w Supabase
--  1) ZMIEŃ w linii oznaczonej "ZMIEŃ TO" adres e-mail na swój (ten sam,
--     którym będziesz się logować do panelu).
--  2) Wklej cały plik do: Supabase → SQL Editor → New query → Run.
--  Skrypt można uruchomić ponownie bez szkody.
--  <!-- test -->
-- =====================================================================

-- ---------- Kto jest administratorem (tylko to konto może zmieniać stronę) ----------
create or replace function public.is_admin()
returns boolean
language sql
stable
as $$
  select lower(coalesce(auth.jwt() ->> 'email', '')) = lower('TWOJ_EMAIL@TUTAJ.pl')   -- <<< ZMIEŃ TO
     and coalesce((auth.jwt() ->> 'is_anonymous')::boolean, false) = false;
$$;

-- ---------- Tabele ----------
create table if not exists public.site (
  id   text primary key,
  data jsonb not null default '{}'::jsonb
);

create table if not exists public.entries (
  id         text primary key default ('e' || substr(md5(random()::text || clock_timestamp()::text), 1, 14)),
  country    text not null check (country in ('libya', 'cyprus')),
  artist     text not null check (char_length(btrim(artist)) between 1 and 60),
  song       text not null check (char_length(btrim(song))   between 1 and 80),
  created_at timestamptz not null default now()
);

create table if not exists public.scores (
  id     text primary key references public.entries(id) on delete cascade,
  jury   int  not null default 0 check (jury between 0 and 100),
  scored boolean not null default false
);

create table if not exists public.votes (
  uid    uuid primary key references auth.users(id) on delete cascade,
  libya  text references public.entries(id) on delete set null,
  cyprus text references public.entries(id) on delete set null
);

-- ---------- Zabezpieczenia (Row Level Security) ----------
alter table public.site    enable row level security;
alter table public.entries enable row level security;
alter table public.scores  enable row level security;
alter table public.votes   enable row level security;

-- treści strony i lista uczestników: czyta każdy, zmienia tylko admin
drop policy if exists site_read     on public.site;
drop policy if exists site_admin    on public.site;
create policy site_read  on public.site for select using (true);
create policy site_admin on public.site for all to authenticated using (public.is_admin()) with check (public.is_admin());

drop policy if exists entries_read  on public.entries;
drop policy if exists entries_admin on public.entries;
create policy entries_read  on public.entries for select using (true);
create policy entries_admin on public.entries for all to authenticated using (public.is_admin()) with check (public.is_admin());

-- punkty jury: widzi i zmienia tylko admin (widzowie nie widzą ich nigdy)
drop policy if exists scores_admin  on public.scores;
create policy scores_admin on public.scores for all to authenticated using (public.is_admin()) with check (public.is_admin());

-- głosy: widz widzi tylko własny; admin widzi i zarządza wszystkimi.
-- Widz NIE może zapisywać głosów bezpośrednio – tylko przez funkcję cast_vote poniżej.
drop policy if exists votes_read_own on public.votes;
drop policy if exists votes_admin    on public.votes;
create policy votes_read_own on public.votes for select to authenticated using (uid = auth.uid() or public.is_admin());
create policy votes_admin    on public.votes for all    to authenticated using (public.is_admin()) with check (public.is_admin());

-- ---------- Oddawanie głosu (sprawdza, czy głosowanie jest otwarte) ----------
create or replace function public.cast_vote(p_country text, p_entry text)
returns void
language plpgsql
security definer
set search_path = public
as $$
declare
  v_open boolean;
begin
  if auth.uid() is null then
    raise exception 'Brak sesji';
  end if;
  if p_country not in ('libya', 'cyprus') then
    raise exception 'Nieprawidłowy kraj';
  end if;

  select coalesce((data -> 'vote' ->> p_country)::boolean, false) into v_open
  from public.site where id = 'content';
  if not coalesce(v_open, false) then
    raise exception 'Głosowanie jest zamknięte';
  end if;

  if not exists (select 1 from public.entries where id = p_entry and country = p_country) then
    raise exception 'Nie ma takiego uczestnika';
  end if;

  insert into public.votes (uid, libya, cyprus)
  values (
    auth.uid(),
    case when p_country = 'libya'  then p_entry end,
    case when p_country = 'cyprus' then p_entry end
  )
  on conflict (uid) do update set
    libya  = case when p_country = 'libya'  then p_entry else public.votes.libya  end,
    cyprus = case when p_country = 'cyprus' then p_entry else public.votes.cyprus end;
end;
$$;

revoke all on function public.cast_vote(text, text) from public, anon;
grant execute on function public.cast_vote(text, text) to authenticated;

-- ---------- Zdjęcia (publiczny odczyt, wgrywanie tylko admin) ----------
insert into storage.buckets (id, name, public)
values ('photos', 'photos', true)
on conflict (id) do nothing;

drop policy if exists photos_admin_insert on storage.objects;
drop policy if exists photos_admin_delete on storage.objects;
create policy photos_admin_insert on storage.objects for insert to authenticated
  with check (bucket_id = 'photos' and public.is_admin());
create policy photos_admin_delete on storage.objects for delete to authenticated
  using (bucket_id = 'photos' and public.is_admin());
-- =====================================================================
--  VHS – włączenie ARTYKUŁÓW (uruchom raz w Supabase → SQL Editor → Run)
--  Skrypt można uruchomić ponownie bez szkody.
-- =====================================================================
create table if not exists public.articles (
  id           text primary key default ('a' || substr(md5(random()::text || clock_timestamp()::text), 1, 12)),
  title        text not null check (char_length(btrim(title)) between 1 and 200),
  lead         text not null default '' check (char_length(lead) <= 600),
  body         text not null default '' check (char_length(body) <= 100000),
  img          text,
  author       text not null default '' check (char_length(author) <= 80),
  published_at date not null default current_date,
  created_at   timestamptz not null default now()
);

alter table public.articles enable row level security;

drop policy if exists articles_read  on public.articles;
drop policy if exists articles_admin on public.articles;
create policy articles_read  on public.articles for select using (true);
create policy articles_admin on public.articles for all to authenticated
  using (public.is_admin()) with check (public.is_admin());

grant select on public.articles to anon, authenticated;
grant insert, update, delete on public.articles to authenticated;
