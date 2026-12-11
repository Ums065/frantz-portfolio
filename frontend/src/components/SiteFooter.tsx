import { Link } from 'react-router-dom'
import { SocialLinks } from './SocialIcons'
import { BRAND_LOGO, FRANTZ_SIGNATURE } from '../lib/brandAssets'

const logo = BRAND_LOGO

/* Shared footer used across pages. The subscribe form id (`subscribe-form`)
   is wired by useSiteInteractions to the API. */
export default function SiteFooter() {
  return (
    <footer className="footer" id="site-footer">
      <div className="wrap">
        <div className="footer__top">
          <div className="footer__brand">
            <div className="fmono">
              <span className="lm"><img src={logo} alt="FC" /></span>
              <div><div className="fname gold-text">Frantz Coutard</div><div className="ftag">From Community to Legacy</div></div>
            </div>
            <p style={{ color: 'var(--muted)', fontSize: 13, marginTop: 20, maxWidth: 260 }}>Building technology that serves people - connecting businesses, communities, and opportunity.</p>
          </div>

          <div>
            <h5>Stay Connected</h5>
            <p style={{ color: 'var(--muted)', fontSize: 13 }}>Get updates on new projects, events, and community initiatives.</p>
            <form className="subscribe" id="subscribe-form">
              <input type="email" placeholder="Enter your email" required aria-label="Email" />
              <button type="submit">Subscribe</button>
            </form>
          </div>

          <div>
            <h5>Navigation</h5>
            <ul>
              <li><Link to="/about">About</Link></li>
              <li><Link to="/projects">Projects</Link></li>
              <li><Link to="/awards">Awards</Link></li>
              <li><Link to="/references">Press &amp; Records</Link></li>
              <li><Link to="/photos">Photo Gallery</Link></li>
              <li><a href="/#speaking">Speaking</a></li>
              <li><Link to="/events">Events</Link></li>
              <li><Link to="/media">Media</Link></li>
              <li><Link to="/resources">Resources</Link></li>
              <li><Link to="/new-school">Challenge</Link></li>
              <li><Link to="/store">Merchandise</Link></li>
              <li><Link to="/blog">Blog &amp; News</Link></li>
              <li><Link to="/partner">Our Partners</Link></li>
              <li><Link to="/contact">Contact</Link></li>
            </ul>
          </div>

          <div>
            <h5>Portals</h5>
            <ul>
              <li><Link to="/business">Business</Link></li>
              <li><Link to="/sponsor">Sponsor</Link></li>
              <li><Link to="/partner-portal">Partner</Link></li>
              <li><Link to="/media-portal">Media</Link></li>
              <li><Link to="/volunteer">Volunteer</Link></li>
            </ul>
          </div>

          <div className="footer__sign">
            <img className="sg signature-mark" src={FRANTZ_SIGNATURE} alt="Frantz Coutard signature" loading="lazy" decoding="async" />
            <div className="sgt">Building Technology<br />That Serves People</div>
          </div>
        </div>

        <nav className="footer__legal" aria-label="Legal">
          <Link to="/rules">Official Rules</Link>
          <span aria-hidden="true">|</span>
          <Link to="/terms">Terms of Use</Link>
          <span aria-hidden="true">|</span>
          <Link to="/privacy">Privacy Notice</Link>
          <span aria-hidden="true">|</span>
          <Link to="/content-disclaimer">Content Disclaimer</Link>
        </nav>

        <div className="footer__bar">
          <div className="cr">&copy; 2026 Frantz Coutard. All Rights Reserved.</div>
          <SocialLinks variant="bar" />
        </div>
      </div>
    </footer>
  )
}
