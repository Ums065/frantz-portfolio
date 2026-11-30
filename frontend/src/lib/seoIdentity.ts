/* One identity for Frantz Coutard across every structured-data block on the site.

   The full Person node (name, job title, employer, portrait, profiles) lives once,
   in index.html, with this @id. Everything else - a BlogPosting's author, the
   ProfilePage on /about, an Event's performer - points at it by @id instead of
   describing a second, slightly different Person. Two descriptions of one person
   is what makes a search engine unsure which is right.

   Keep these values identical to the Person node in index.html and to PERSON_ID
   in spa.php. */

export const SITE_ORIGIN = 'https://frantzcoutard.com'
export const PERSON_ID = `${SITE_ORIGIN}/#person`

/** A reference to the one Person node, for use as an author / performer / mainEntity. */
export const PERSON_REF = { '@type': 'Person', '@id': PERSON_ID, name: 'Frantz Coutard', url: `${SITE_ORIGIN}/` } as const

/** The approved studio portrait - a real photograph, not the FC logo. */
export const PERSON_PORTRAIT = `${SITE_ORIGIN}/assets/awards/frantz-coutard.webp`
