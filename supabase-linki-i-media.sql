-- ============================================================
--  VHS – ładne linki artykułów (slug) + zdjęcia i filmy w artykułach
--  Uruchom raz w Supabase: SQL Editor -> New query -> wklej -> Run
--  Można uruchamiać wielokrotnie (jest bezpieczny).
-- ============================================================

-- 1. Kolumna z adresem artykułu
alter table public.articles add column if not exists slug text;

-- 2. Funkcja zamieniająca tytuł na adres: "Nowy Film – Łódź!" -> "nowy-film-lodz"
create or replace function public.vhs_slugify(t text) returns text
language sql immutable as $$
  select left(trim(both '-' from regexp_replace(
           translate(lower(coalesce(t,'')), 'ąćęłńóśźżäöüéèàñç', 'acelnoszzaoueeanc'),
           '[^a-z0-9]+', '-', 'g')), 70)
$$;

-- 3. Nadanie adresów istniejącym artykułom (po tytule; powtórzenia dostają -2, -3...)
with s as (
  select id,
         public.vhs_slugify(title) as base,
         row_number() over (partition by public.vhs_slugify(title) order by created_at, id::text) as rn
  from public.articles
  where slug is null or slug = ''
)
update public.articles a
set slug = case
             when s.base = '' then 'artykul-' || substr(a.id::text, 1, 6)
             when s.rn = 1    then s.base
             else s.base || '-' || s.rn
           end
from s
where a.id = s.id;

-- 4. Adres musi być unikalny
create unique index if not exists articles_slug_key on public.articles (slug);

-- 5. Zabezpieczenie: jeśli artykuł dodany bez adresu, baza sama go nada
create or replace function public.articles_set_slug() returns trigger
language plpgsql as $$
declare base text; cand text; n int := 1;
begin
  if new.slug is null or new.slug = '' then
    base := public.vhs_slugify(new.title);
    if base = '' then base := 'artykul'; end if;
    cand := base;
    while exists (select 1 from public.articles where slug = cand and id <> new.id) loop
      n := n + 1; cand := base || '-' || n;
    end loop;
    new.slug := cand;
  end if;
  return new;
end $$;

drop trigger if exists articles_set_slug on public.articles;
create trigger articles_set_slug before insert on public.articles
  for each row execute function public.articles_set_slug();

-- 6. Wideo w bucketcie "photos": zezwól na filmy do 50 MB (limit darmowego planu)
update storage.buckets
set file_size_limit = 52428800,
    allowed_mime_types = array['image/jpeg','image/png','image/webp','image/gif','image/svg+xml',
                               'video/mp4','video/webm','video/quicktime']
where id = 'photos';
