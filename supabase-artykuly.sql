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
