import test from 'node:test'
import assert from 'node:assert/strict'
import { websiteMetadata } from '../src/lib/websiteMetadata.js'
import { websiteMetadata as editorMetadata } from '../../admin/src/lib/websiteMetadata.js'

test('custom SEO wins; blank metadata follows trimmed website identity in editor and homepage', () => {
  const cases = [
    [{name:' My club ',tagline:' Play together ',metaTitle:' Custom title ',metaDescription:' Custom description '}, {title:'Custom title',description:'Custom description'}],
    [{name:' My club ',tagline:' Play together ',metaTitle:' ',metaDescription:''}, {title:'My club',description:'Play together'}],
    [{name:'Bookboll',tagline:'',metaTitle:'',metaDescription:''}, {title:'Bookboll',description:'Book courts, join games and find classes near you.'}],
  ]
  for (const [brand, expected] of cases) {
    assert.deepEqual(websiteMetadata(brand), expected)
    assert.deepEqual(editorMetadata(brand), expected)
  }
})
