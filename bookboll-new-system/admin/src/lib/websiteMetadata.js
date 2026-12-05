// The editor snippet and homepage use the same identity fallback order.
export function websiteMetadata(brand = {}) {
  const text = value => typeof value === 'string' ? value.trim() : ''
  return {
    title: text(brand.metaTitle) || text(brand.name) || 'Bookboll',
    description: text(brand.metaDescription) || text(brand.tagline) || 'Book courts, join games and find classes near you.',
  }
}
