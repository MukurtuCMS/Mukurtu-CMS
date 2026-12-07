"use strict";

const { series, parallel, watch, src, dest } = require("gulp");
const stylelint = require("stylelint");
// gulp-autoprefixer is ESM-only from v10, so require() hands back the
// module namespace ({ default: fn }) rather than the function itself, and
// calling it throws "autoprefixer is not a function". Existing checkouts
// kept working only because their node_modules predated the v10 bump; a
// clean npm ci could not build the theme at all. Take .default when it is
// there so this keeps working either side of that boundary.
const autoprefixerModule = require("gulp-autoprefixer");
const autoprefixer = autoprefixerModule.default ?? autoprefixerModule;
const sourcemaps = require("gulp-sourcemaps");
const dartSass = require("sass");
const gulpSass = require("gulp-sass");
const { ESLint } = require("eslint");
const esbuild = require("esbuild");
const fs = require("fs");
const { Transform } = require("stream");

const sassCompiler = gulpSass(dartSass);

async function lintStyles(cb) {
  return stylelint.lint({
    files: [
      "./components/**/*.scss",
      "./css/*.css"
    ],
    formatter: 'string',
    console: true
  })
    .then((data) => {
      process.stdout.write(data.report);
      cb();
    })
    .catch((err) => {
      console.error(err.stack);
      cb(err);
    });
}

function buildStyles() {
  return src("./components/**/*.scss")
    .pipe(sourcemaps.init())
    .pipe(sassCompiler({ style: "expanded" }).on("error", sassCompiler.logError))
    .pipe(autoprefixer("last 2 versions"))
    .pipe(sourcemaps.write("."))
    .pipe(dest("./css"));
}

async function lintAndFixJS(eslint, filePaths) {
  const results = await eslint.lintFiles(filePaths);
  await ESLint.outputFixes(results);
  return results;
}

function outputJSLintingResults(results) {
  const problems = results.reduce(
    (acc, result) => acc + result.errorCount + result.warningCount,
    0,
  );
  if (problems > 0) {
    for (const result of results) {
      console.log(result.filePath);
      for (const message of result.messages) {
        console.log(`\t${message.ruleId}: ${message.message} on line ${message.line}`);
      }
      console.log("\n");
    }
  }
  return results;
}

async function lintScripts() {
  const results = await lintAndFixJS(
    new ESLint({
      fix: true,
      errorOnUnmatchedPattern: false,
    }),
    [
      "./components/**/*.js",
      "./js/**/*.js",
      "./js/**/*.mjs"
    ]
  );
  return outputJSLintingResults(results);
}

function copyLibraries() {
  // Ensure libraries directory exists.
  const librariesDir = "./libraries";
  if (!fs.existsSync(librariesDir)) {
    fs.mkdirSync(librariesDir, { recursive: true });
  }

  // Copy GLightbox files.
  src([
    "./node_modules/glightbox/dist/css/glightbox.min.css",
    "./node_modules/glightbox/dist/js/glightbox.min.js"
  ])
  .pipe(dest("./libraries/glightbox"));

  // Copy model-viewer (three.js bundled in) and the decoders it would
  // otherwise download from gstatic.com. encoding: false keeps gulp 5 from
  // reading the .wasm files as text, which corrupts them.
  src([
    "./node_modules/@google/model-viewer/dist/model-viewer.min.js",
    "./node_modules/@google/model-viewer/LICENSE",
  ])
  .pipe(dest("./libraries/model-viewer"));
  src([
    "./node_modules/three/examples/jsm/libs/draco/gltf/draco_decoder.js",
    "./node_modules/three/examples/jsm/libs/draco/gltf/draco_decoder.wasm",
    "./node_modules/three/examples/jsm/libs/draco/gltf/draco_wasm_wrapper.js",
  ], { encoding: false })
  .pipe(dest("./libraries/model-viewer/draco"));
  src([
    "./node_modules/three/examples/jsm/libs/basis/basis_transcoder.js",
    "./node_modules/three/examples/jsm/libs/basis/basis_transcoder.wasm",
  ], { encoding: false })
  .pipe(dest("./libraries/model-viewer/basis"));

  // model-viewer has its own copy of the meshopt decoder, but only uses it
  // once this script has loaded. It's loaded as a classic script, which the
  // .cjs build works as, and served as JavaScript only with a .js name.
  src("./node_modules/meshoptimizer/meshopt_decoder.cjs")
  .pipe(new Transform({
    objectMode: true,
    transform(file, encoding, callback) {
      file.extname = ".js";
      callback(null, file);
    },
  }))
  .pipe(dest("./libraries/model-viewer/meshopt"));

  // Converts PLY and STL models to GLB, with the parts of three.js it uses.
  // The copies above finish on their own.
  return esbuild.build({
    entryPoints: ["./js/model-3d-convert.mjs"],
    bundle: true,
    minify: true,
    format: "esm",
    outfile: "./libraries/model-viewer/model-3d-convert.min.js",
  });
}

function watchFiles() {
  watch("./components/**/*.scss", function watchScss(cb) {
    series(lintStyles, buildStyles)((err) => {
      if (err) {
        console.error(err);
      }
      cb();
    });
  });
  watch([
    "./js/**/*.js",
    "./components/**/*.js",
  ], lintScripts);
  watch([
    "./css/00-base/**/*.css",
    "./css/leaflet-overrides.css"
  ], lintStyles)
}

exports.eslint = lintScripts;
exports.stylelint = lintStyles;
exports.buildSass = buildStyles;
exports.copyLibraries = copyLibraries;
exports.sass = series(lintStyles, buildStyles);
exports.watch = watchFiles;

exports.default = parallel(lintScripts, series(lintStyles, buildStyles), copyLibraries);
