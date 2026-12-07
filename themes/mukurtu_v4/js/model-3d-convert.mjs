/**
 * @file
 * Converts a PLY or STL 3D model to GLB, the format model-viewer reads.
 *
 * gulp bundles this with the parts of three.js it uses into
 * libraries/model-viewer/model-3d-convert.min.js. media-3d-model.js loads
 * that only when a page shows a model that needs converting. The file on the
 * site stays as it was uploaded.
 *
 * @see \Drupal\mukurtu_media\ModelViewer::CONVERTED_EXTENSIONS
 */
import { Mesh, MeshStandardMaterial, Points, PointsMaterial, Scene } from 'three';
import { GLTFExporter } from 'three/examples/jsm/exporters/GLTFExporter.js';
import { PLYLoader } from 'three/examples/jsm/loaders/PLYLoader.js';
import { STLLoader } from 'three/examples/jsm/loaders/STLLoader.js';

const LOADERS = {
  ply: PLYLoader,
  stl: STLLoader,
};

/**
 * Fetches a model and returns it as a GLB.
 *
 * @param {string} url
 *   The model's URL.
 * @param {string} format
 *   Its file extension: ply or stl.
 *
 * @return {Promise<Blob>}
 *   The model as a GLB.
 */
export async function toGlb(url, format) {
  const Loader = LOADERS[format];
  if (!Loader) {
    throw new Error(`Unsupported 3D model format: ${format}`);
  }
  const response = await fetch(url);
  if (!response.ok) {
    throw new Error(`The 3D model couldn't be fetched: ${response.status}`);
  }
  const geometry = new Loader().parse(await response.arrayBuffer());
  const vertexColors = geometry.hasAttribute('color');

  // A PLY without faces is a point cloud. model-viewer draws its points one
  // pixel across.
  let object;
  if (format === 'ply' && !geometry.index) {
    object = new Points(geometry, new PointsMaterial({ vertexColors }));
  }
  else {
    // STL files often have no normals, or wrong ones, and the model is then
    // drawn flat. A PLY may have none.
    if (format === 'stl' || !geometry.hasAttribute('normal')) {
      geometry.computeVertexNormals();
    }
    object = new Mesh(geometry, new MeshStandardMaterial({
      // Without colors of its own, the model is mid grey, not white, so its
      // edges show against the viewer's light background.
      color: vertexColors ? 0xffffff : 0x8c8c8c,
      vertexColors,
      roughness: 0.8,
    }));
  }

  const scene = new Scene();
  scene.add(object);
  const glb = await new GLTFExporter().parseAsync(scene, { binary: true });
  return new Blob([glb], { type: 'model/gltf-binary' });
}
