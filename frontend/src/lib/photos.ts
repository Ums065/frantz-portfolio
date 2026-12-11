/* Official Photography & Media Gallery (/photos): shared types + the six fixed categories.
   The category keys, labels and one-line descriptions mirror images_categories() in
   api/images.php - the server returns them too; this copy lets the filter bar and the
   section headings render before the data arrives. */

export interface GalleryPhoto {
  id: number
  title: string
  alt: string
  caption: string
  description: string
  credit: string
  date: string | null
  category: string
  category_label: string
  src: string
  srcset: string
  width: number
  height: number
}

export interface PhotoCategory { key: string; label: string; description: string }

export interface PhotosPayload { categories: PhotoCategory[]; photos: GalleryPhoto[] }

export const PHOTO_CATEGORIES: PhotoCategory[] = [
  { key: 'executive-portraits', label: 'Executive portraits', description: 'Official headshots and professional portraits' },
  { key: 'awards-recognitions', label: 'Awards & recognitions', description: 'Documented ceremonies and recognitions' },
  { key: 'community-leadership', label: 'Community leadership', description: 'Actual charitable initiatives and volunteer work' },
  { key: 'technology-innovation', label: 'Technology & innovation', description: 'Product demonstrations and installations' },
  { key: 'media-speaking', label: 'Media & speaking', description: 'Actual interviews, panels and appearances' },
  { key: 'strategic-collaborations', label: 'Strategic collaborations', description: 'Authorized photographs of genuine relationships' },
]

/** "2026-03-04" -> "March 4, 2026" (no timezone drift: the date is parsed as a plain calendar date). */
export function photoDateLabel(iso: string | null): string {
  if (!iso) return ''
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso)
  if (!m) return ''
  return new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3])).toLocaleDateString('en-US', { year: 'numeric', month: 'long', day: 'numeric' })
}
