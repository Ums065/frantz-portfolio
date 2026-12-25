/* External supporting references for FrantzCoutard.com (client brief, Dec 2026).

   Three groups, kept apart on purpose:
     government  - official recognitions on a public record
     media       - published interviews and press coverage
     directory   - business directories, registries and organisational profiles

   RULES FOR EDITING THIS FILE
   - Every fact below was read from the source page on 2026-12-10 (the OpenGov NY entry from
     client-supplied screenshots), except where `verified: false` is set. Those pages could not
     be fetched (blocked / server error), so their description is limited to what the client
     supplied. Fill in `date` / `description` before treating them as confirmed.
   - Do not add claims the source does not make. Interview figures such as audience size or
     pricing are the interviewee's own promotional statements and are deliberately left out.
   - A URL can appear only once (see `dedupeByUrl`). */

export type RefGroup = 'government' | 'media' | 'directory'

export interface ExternalRef {
  id: string
  group: RefGroup
  title: string
  source: string
  /* Human-readable date as shown on, or established by, the source. Omitted when unknown. */
  dateLabel?: string
  /* ISO date (YYYY-MM-DD, or YYYY-MM) used for sorting and structured data. */
  iso?: string
  description: string
  url: string
  /* The button text: "View Original Source" or, for interviews, "Read Original Interview". */
  cta: string
  /* false = the page could not be fetched when this was added; see the note above. */
  verified: boolean
}

export const GROUP_META: Record<RefGroup, { id: string; heading: string; sub: string }> = {
  government: {
    id: 'government',
    heading: 'Government & Official Recognitions',
    sub: 'Resolutions, programs and announcements published by government bodies and official organizers.',
  },
  media: {
    id: 'media',
    heading: 'Published Media & Interviews',
    sub: 'Interviews and press coverage published by independent outlets.',
  },
  directory: {
    id: 'directory',
    heading: 'Business Directory & Organizational References',
    sub: 'Business listings, registrations and profiles that document the companies behind the work.',
  },
}

const refs: ExternalRef[] = [
  /* ---------------- Government & official recognitions ---------------- */
  {
    id: 'ny-assembly-resolution-k998',
    group: 'government',
    title: 'New York State Assembly Resolution K998',
    source: 'New York State Senate — Open Legislation',
    dateLabel: 'March 4, 2026',
    iso: '2026-03-04',
    description:
      'Assembly Resolution No. 998 (2025-K998), introduced and adopted March 4, 2026, honoring Frantz Coutard upon the occasion of his designation for special recognition at the Dr. Martin Luther King, Jr. Visionary Awards Gala on March 22, 2026.',
    url: 'https://www.nysenate.gov/legislation/bills/2025/K998',
    cta: 'View Original Source',
    verified: true,
  },
  {
    id: 'mlk-gala-program',
    group: 'government',
    title: 'Official MLK Visionary Awards Gala Program',
    source: 'King Visionary Awards (drkingaward.com)',
    dateLabel: 'Gala: March 22, 2026',
    iso: '2026-03-22',
    description:
      'The official program of the Dr. Martin Luther King, Jr. Visionary Awards Gala, 2026 edition, listing the honorees. The gala took place on March 22, 2026 at Crest Hollow Country Club in Woodbury, New York.',
    url: 'https://drkingaward.com/program/',
    cta: 'View Original Source',
    verified: true,
  },
  {
    id: 'nassau-legislature-recognition',
    group: 'government',
    title: 'Nassau County Legislature Recognition',
    source: 'Nassau County Government — Civic Alerts',
    description:
      'Official Nassau County announcement of a Nassau County Legislature recognition of Frantz Coutard.',
    url: 'https://www.nassaucountyny.gov/CivicAlerts.aspx?AID=11509&ARC=12996',
    cta: 'View Original Source',
    verified: false,
  },

  /* ---------------- Published media & interviews ---------------- */
  {
    /* Read from the source page on 2026-12-25. */
    id: 'qns-south-hollis-toy-drive-2026',
    group: 'media',
    title: 'Queens nonprofit spreads holiday cheer with toy drive at South Hollis Library ahead of Christmas',
    source: 'QNS (Schneps Media) — by Shane O’Brien',
    dateLabel: 'December 24, 2026',
    iso: '2026-12-24',
    description:
      'News coverage of the December 23, 2026 toy drive held by TrendCatch Gives Back Inc at the Queens Public Library South Hollis branch, where 500 toys were given to local children. Frantz Coutard, the founder, is quoted on why the giveaway matters to him.',
    url: 'https://qns.com/2026/12/south-hollis-christmas-toy-drive/',
    cta: 'View Original Source',
    verified: true,
  },
  {
    /* Read from the source page on 2026-12-24. */
    id: 'manhattan-business-review-2026',
    group: 'media',
    title: 'Building Technology for Neighborhood Merchants',
    source: 'The Manhattan Business Review',
    dateLabel: 'December 23, 2026',
    iso: '2026-12-23',
    description:
      'A Q&A interview in which Frantz Coutard, founder of Trend Catch Network, discusses building affordable digital signage and savings tools for independent merchants in Queens and Nassau County.',
    url: 'https://tmbusinessnyc.org/story/building-technology-for-neighborhood-merchants/',
    cta: 'Read Original Interview',
    verified: true,
  },
  {
    id: 'omega-underground-2022',
    group: 'media',
    title: 'How Frantz Coutard Is Achieving Success in Out of Home Advertising for Politicians and Supermarkets',
    source: 'Omega Underground — interview by Pierre Zarokian',
    dateLabel: 'May 6, 2022',
    iso: '2022-05-06',
    description:
      'A Q&A interview in which Frantz Coutard describes his background in sales and computer science, how he began in January 2019 with an out-of-home advertising campaign for a supermarket, and how his subscription model works for local businesses and political campaigns.',
    url: 'https://omegaunderground.com/how-frantz-coutard-is-achieving-success-in-out-of-home-advertising-for-politicians-and-supermarkets/',
    cta: 'Read Original Interview',
    verified: true,
  },
  {
    id: 'radio-tele-solidarite-2020',
    group: 'media',
    title: 'Talk Show with Leaders of the Haitian Community of Long Island',
    source: 'Radio Télé Solidarité — via the Solidarité Flash blog',
    dateLabel: 'November 22, 2020',
    iso: '2020-11-22',
    description:
      'Frantz Coutard appears as one of six panelists on a Radio Télé Solidarité talk show with Haitian community leaders of Long Island, moderated by Yolette Williams, discussing Haitian businesses in New York. Announced as airing on Cablevision on November 21 and 24, 2020. The post is published in French and English.',
    url: 'https://solidariteflash.wordpress.com/2020/11/22/7907/',
    cta: 'Read Original Interview',
    verified: true,
  },

  /* ---------------- Business directory & organizational references ---------------- */
  {
    id: 'bbb-trendcatch-advertising',
    group: 'directory',
    title: 'TrendCatch Advertising Digital LLC — Business Profile',
    source: 'Better Business Bureau (BBB Serving Metropolitan New York)',
    dateLabel: 'Business started November 6, 2018',
    iso: '2018-11-06',
    description:
      'BBB business profile for TrendCatch Advertising Digital LLC of Hempstead, New York. It lists a business start and incorporation date of November 6, 2018 and names Frantz Coutard as CEO.',
    url: 'https://www.bbb.org/us/ny/hempstead/profile/advertising/trendcatch-advertising-digital-llc-0121-87177214',
    cta: 'View Original Source',
    verified: true,
  },
  {
    /* Read from screenshots of the page supplied by the client (the page blocks automated
       fetches with HTTP 403). The registered service-of-process address and the filing agent
       are deliberately not published here. */
    id: 'opengovny-corporation-7968679',
    group: 'directory',
    title: 'Trend Catch Network Inc — New York Corporate Registration',
    source: 'OpenGov NY — New York State Department of State records',
    dateLabel: 'Authority filed June 29, 2026',
    iso: '2026-06-29',
    description:
      'Public record (DOS ID 7968679) for Trend Catch Network Inc, a Delaware corporation (incorporated June 16, 2026) that filed an Application of Authority to do business in New York on June 29, 2026; approved July 16, 2026. Entity type: Foreign Business Corporation, Queens County, status Active.',
    url: 'https://opengovny.com/corporation/7968679',
    cta: 'View Original Source',
    verified: true,
  },
  {
    id: 'trendcatch-biz-ceo',
    group: 'directory',
    title: 'Historical CEO Biography',
    source: 'TrendCatch (trendcatch.biz) — original company website',
    description:
      'The CEO biography of Frantz Coutard on the original TrendCatch company website.',
    url: 'https://trendcatch.biz/our-ceo/',
    cta: 'View Original Source',
    verified: false,
  },
  {
    id: 'charity-navigator-882763005',
    group: 'directory',
    title: 'TrendCatch Gives Back Inc — Charity Navigator Profile',
    source: 'Charity Navigator',
    description:
      'Charity Navigator listing for TrendCatch Gives Back Inc (EIN 882763005), the nonprofit behind the Student Impact Challenge.',
    url: 'https://www.charitynavigator.org/ein/882763005',
    cta: 'View Original Source',
    verified: true,
  },
]

/* One card per URL, however the list is edited. Compares host + path + query, ignoring
   protocol, "www." and a trailing slash. */
const norm = (u: string) =>
  u.trim().toLowerCase().replace(/^https?:\/\//, '').replace(/^www\./, '').replace(/\/+$/, '')

export function dedupeByUrl<T extends { url: string }>(list: T[]): T[] {
  const seen = new Set<string>()
  return list.filter((r) => {
    const k = norm(r.url)
    if (seen.has(k)) return false
    seen.add(k)
    return true
  })
}

export const externalRefs: ExternalRef[] = dedupeByUrl(refs)

export const refsByGroup = (g: RefGroup) => externalRefs.filter((r) => r.group === g)

/* Documented timeline, 2018 -> present. Each entry is something a listed source states;
   `ref` is the card it is evidenced by. Entries are not invented from memory. */
export interface TimelineEntry {
  when: string
  iso: string
  text: string
  ref: string
}

export const documentedTimeline: TimelineEntry[] = [
  { when: 'November 2018', iso: '2018-11-06', text: 'TrendCatch Advertising Digital LLC starts business (BBB lists November 6, 2018).', ref: 'bbb-trendcatch-advertising' },
  { when: 'January 2019', iso: '2019-01', text: 'Begins with an out-of-home advertising campaign for a supermarket, as described in the 2022 interview.', ref: 'omega-underground-2022' },
  { when: 'November 2020', iso: '2020-11-22', text: 'Panelist on a Radio Télé Solidarité talk show with Haitian community leaders of Long Island.', ref: 'radio-tele-solidarite-2020' },
  { when: 'May 2022', iso: '2022-05-06', text: 'Interviewed by Omega Underground on out-of-home advertising.', ref: 'omega-underground-2022' },
  { when: 'June 2026', iso: '2026-06-29', text: 'Trend Catch Network Inc (Delaware, incorporated June 16, 2026) files its Application of Authority to do business in New York; approved July 16, 2026.', ref: 'opengovny-corporation-7968679' },
  { when: 'March 4, 2026', iso: '2026-03-04', text: 'New York State Assembly adopts Resolution K998 honoring Frantz Coutard.', ref: 'ny-assembly-resolution-k998' },
  { when: 'March 22, 2026', iso: '2026-03-22', text: 'Designated for special recognition at the Dr. Martin Luther King, Jr. Visionary Awards Gala.', ref: 'mlk-gala-program' },
  { when: 'December 2026', iso: '2026-12-23', text: 'Interviewed by The Manhattan Business Review on technology for neighborhood merchants.', ref: 'manhattan-business-review-2026' },
  { when: 'December 2026', iso: '2026-12-24', text: 'QNS covers the TrendCatch Gives Back holiday toy drive at the South Hollis branch of Queens Public Library.', ref: 'qns-south-hollis-toy-drive-2026' },
]
